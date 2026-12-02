<?php

declare(strict_types=1);

namespace LunvexMail\Mail;

use InvalidArgumentException;
use PDO;

/**
 * Deterministic Anti-Spam engine managing normalized allow/block lists, ordered user rules,
 * optional trusted Rspamd integration, conflict precedence, and synthetic rule testing.
 *
 * Precedence order (explicitly documented):
 *  1. Manual message override ('not_spam' / 'spam') preserved across rescans
 *  2. Exact email Blocklist -> Quarantine
 *  3. Email/Domain Allowlist -> Allow (note: From-header match never implies SPF/DKIM bypass)
 *  4. Domain Blocklist -> Quarantine
 *  5. Ordered enabled Custom Rules (priority ASC, id ASC) -> allow / tag / quarantine
 *  6. Inbound rate limit violation ('quarantine' mode) -> Quarantine
 *  7. Optional Rspamd scan (score >= quarantineThreshold -> Quarantine; opt-in SMTP reject when configured)
 *  8. Default -> Inbox
 */
final class SpamFilterService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?RspamdAdapterInterface $rspamd = null,
    ) {
    }

    /**
     * Evaluates incoming or synthetic message attributes against saved lists, rules, and optional Rspamd result.
     *
     * @param array<string, mixed>      $spamPolicy
     * @param array<string, mixed>|null $rspamdResult
     * @return array{
     *   isSpam: bool,
     *   action: string,
     *   score: float|null,
     *   source: string|null,
     *   reason: string|null,
     *   matchedRuleId: int|null,
     *   authResults: array<string, mixed>|null,
     *   authBypassPrevented: bool
     * }
     */
    public function evaluate(
        string $envelopeSender,
        string $fromAddress,
        string $subject,
        string $bodyText,
        string $rawHeaders,
        array $spamPolicy,
        ?string $rateLimitWarning = null,
        ?array $rspamdResult = null,
        bool $incrementHitCount = true,
    ): array {
        $envSender = strtolower(trim($envelopeSender));
        $fromAddr = strtolower(trim($fromAddress));
        $envDomain = $this->extractDomain($envSender);
        $fromDomain = $this->extractDomain($fromAddr);

        $authResults = is_array($rspamdResult['authResults'] ?? null) ? $rspamdResult['authResults'] : null;
        $rspamdScore = isset($rspamdResult['score']) && is_numeric($rspamdResult['score'])
            ? (float) $rspamdResult['score']
            : null;

        if (empty($spamPolicy['enabled'])) {
            return [
                'isSpam' => false,
                'action' => 'allow',
                'score' => $rspamdScore,
                'source' => null,
                'reason' => null,
                'matchedRuleId' => null,
                'authResults' => $authResults,
                'authBypassPrevented' => false,
            ];
        }

        $lists = $this->loadListEntriesSafe();

        // 2. Exact email blocklist
        $exactBlock = $this->matchListEntry($lists, 'block', 'email', $envSender, $fromAddr, $envDomain, $fromDomain);
        if ($exactBlock !== null) {
            return [
                'isSpam' => true,
                'action' => 'quarantine',
                'score' => $rspamdScore ?? 10.0,
                'source' => 'blocklist',
                'reason' => sprintf('Matched exact blocklist (%s: %s)', $exactBlock['matchedOn'], $exactBlock['pattern']),
                'matchedRuleId' => null,
                'authResults' => $authResults,
                'authBypassPrevented' => false,
            ];
        }

        // 3. Email/Domain allowlist (strictly note when matched only on unauthenticated From header)
        $allowEmail = $this->matchListEntry($lists, 'allow', 'email', $envSender, $fromAddr, $envDomain, $fromDomain);
        $allowDomain = $allowEmail ?? $this->matchListEntry($lists, 'allow', 'domain', $envSender, $fromAddr, $envDomain, $fromDomain);
        if ($allowDomain !== null) {
            $fromOnly = $allowDomain['matchedOn'] === 'from_header';
            return [
                'isSpam' => false,
                'action' => 'allow',
                'score' => $rspamdScore ?? 0.0,
                'source' => 'allowlist',
                'reason' => $fromOnly
                    ? sprintf('Matched From-header allowlist (%s; SMTP authentication not bypassed)', $allowDomain['pattern'])
                    : sprintf('Matched %s allowlist (%s)', $allowDomain['matchedOn'], $allowDomain['pattern']),
                'matchedRuleId' => null,
                'authResults' => $authResults,
                'authBypassPrevented' => $fromOnly,
            ];
        }

        // 4. Domain blocklist
        $domainBlock = $this->matchListEntry($lists, 'block', 'domain', $envSender, $fromAddr, $envDomain, $fromDomain);
        if ($domainBlock !== null) {
            return [
                'isSpam' => true,
                'action' => 'quarantine',
                'score' => $rspamdScore ?? 9.0,
                'source' => 'blocklist',
                'reason' => sprintf('Matched domain blocklist (%s: %s)', $domainBlock['matchedOn'], $domainBlock['pattern']),
                'matchedRuleId' => null,
                'authResults' => $authResults,
                'authBypassPrevented' => false,
            ];
        }

        // 5. Ordered custom rules (priority ASC, id ASC)
        foreach ($this->loadEnabledRulesSafe() as $rule) {
            if ($this->doesRuleMatch($rule, $envSender, $fromAddr, $subject, $bodyText, $rawHeaders)) {
                if ($incrementHitCount) {
                    $this->incrementRuleHitCount((int) $rule['id']);
                }
                $act = (string) $rule['action'];
                return [
                    'isSpam' => $act === 'quarantine',
                    'action' => $act,
                    'score' => $rspamdScore ?? ($act === 'quarantine' ? 8.0 : ($act === 'tag' ? 3.5 : 0.0)),
                    'source' => 'rule',
                    'reason' => sprintf('Rule "%s" (%s %s "%s")', $rule['name'], $rule['target_field'], $rule['match_mode'], $rule['pattern']),
                    'matchedRuleId' => (int) $rule['id'],
                    'authResults' => $authResults,
                    'authBypassPrevented' => false,
                ];
            }
        }

        // 6. Rate limit quarantine fallback
        if ($rateLimitWarning !== null && $rateLimitWarning !== '') {
            return [
                'isSpam' => true,
                'action' => 'quarantine',
                'score' => $rspamdScore ?? 7.0,
                'source' => 'rate_limit',
                'reason' => mb_substr($rateLimitWarning, 0, 250),
                'matchedRuleId' => null,
                'authResults' => $authResults,
                'authBypassPrevented' => false,
            ];
        }

        // 7. Optional Rspamd evaluation (boundary score + opt-in reject)
        if (!empty($spamPolicy['rspamdEnabled']) && is_array($rspamdResult) && ($rspamdResult['status'] ?? '') === 'ok' && $rspamdScore !== null) {
            $rejectThresh = (float) ($spamPolicy['rejectThreshold'] ?? 15.0);
            $quarThresh = (float) ($spamPolicy['quarantineThreshold'] ?? 5.0);
            if (!empty($spamPolicy['optInSmtpReject']) && $rspamdScore >= $rejectThresh) {
                return [
                    'isSpam' => true,
                    'action' => 'reject',
                    'score' => $rspamdScore,
                    'source' => 'rspamd',
                    'reason' => sprintf('Rspamd score %.2f reached opt-in reject threshold (%.2f)', $rspamdScore, $rejectThresh),
                    'matchedRuleId' => null,
                    'authResults' => $authResults,
                    'authBypassPrevented' => false,
                ];
            }
            if ($rspamdScore >= $quarThresh) {
                $topSymbols = array_slice($rspamdResult['symbols'] ?? [], 0, 4);
                return [
                    'isSpam' => true,
                    'action' => 'quarantine',
                    'score' => $rspamdScore,
                    'source' => 'rspamd',
                    'reason' => sprintf('Rspamd score %.2f >= %.2f%s', $rspamdScore, $quarThresh, $topSymbols !== [] ? ' [' . implode(', ', $topSymbols) . ']' : ''),
                    'matchedRuleId' => null,
                    'authResults' => $authResults,
                    'authBypassPrevented' => false,
                ];
            }
        }

        return [
            'isSpam' => false,
            'action' => 'allow',
            'score' => $rspamdScore,
            'source' => $rspamdResult !== null && ($rspamdResult['status'] ?? '') === 'ok' ? 'rspamd' : null,
            'reason' => null,
            'matchedRuleId' => null,
            'authResults' => $authResults,
            'authBypassPrevented' => false,
        ];
    }

    /**
     * @return array{lists: list<array<string, mixed>>, rules: list<array<string, mixed>>}
     */
    public function getListsAndRules(): array
    {
        $lists = [];
        foreach ($this->loadListEntriesSafe() as $row) {
            $lists[] = [
                'id' => (int) $row['id'],
                'listType' => (string) $row['list_type'],
                'entryType' => (string) $row['entry_type'],
                'pattern' => (string) $row['pattern'],
                'includeSubdomains' => (int) $row['include_subdomains'] === 1,
                'scopeField' => (string) $row['scope_field'],
                'note' => $row['note'] !== null ? (string) $row['note'] : null,
                'createdAtUtc' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
            ];
        }

        $rules = [];
        foreach ($this->loadAllRulesSafe() as $r) {
            $rules[] = [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'isEnabled' => (int) $r['is_enabled'] === 1,
                'priority' => (int) $r['priority'],
                'targetField' => (string) $r['target_field'],
                'matchMode' => (string) $r['match_mode'],
                'pattern' => (string) $r['pattern'],
                'action' => (string) $r['action'],
                'hitCount' => (int) $r['hit_count'],
            ];
        }

        return ['lists' => $lists, 'rules' => $rules];
    }

    /**
     * @return array<string, mixed>
     */
    public function addListEntry(
        string $listType,
        string $entryType,
        string $rawPattern,
        bool $includeSubdomains = true,
        string $scopeField = 'both',
        ?string $note = null,
    ): array {
        if (!in_array($listType, ['allow', 'block'], true)) {
            throw new InvalidArgumentException('listType must be allow or block.');
        }
        if (!in_array($entryType, ['email', 'domain'], true)) {
            throw new InvalidArgumentException('entryType must be email or domain.');
        }
        if (!in_array($scopeField, ['envelope_sender', 'from_header', 'both'], true)) {
            throw new InvalidArgumentException('scopeField must be envelope_sender, from_header, or both.');
        }

        $normalized = $this->normalizeListPattern($entryType, $rawPattern);
        $stmt = $this->pdo->prepare(
            'INSERT INTO spam_list_entries (list_type, entry_type, pattern, include_subdomains, scope_field, note, created_at)
             VALUES (:lt, :et, :pat, :sub, :sf, :note, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE include_subdomains = VALUES(include_subdomains), note = VALUES(note)'
        );
        $stmt->execute([
            'lt' => $listType,
            'et' => $entryType,
            'pat' => $normalized,
            'sub' => $includeSubdomains ? 1 : 0,
            'sf' => $scopeField,
            'note' => $note !== null ? mb_substr(trim($note), 0, 255) : null,
        ]);

        return ['listType' => $listType, 'entryType' => $entryType, 'pattern' => $normalized, 'includeSubdomains' => $includeSubdomains, 'scopeField' => $scopeField];
    }

    public function deleteListEntry(int $entryId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM spam_list_entries WHERE id = :id');
        $stmt->execute(['id' => $entryId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createRule(array $input): array
    {
        $name = mb_substr(trim((string) ($input['name'] ?? '')), 0, 120);
        if ($name === '') {
            throw new InvalidArgumentException('Rule name is required.');
        }
        $priority = isset($input['priority']) ? (int) $input['priority'] : 100;
        $priority = max(1, min(10000, $priority));

        $target = (string) ($input['targetField'] ?? 'subject');
        if (!in_array($target, ['envelope_sender', 'from_address', 'subject', 'body_text', 'any_header_text'], true)) {
            throw new InvalidArgumentException('Invalid rule targetField.');
        }
        $mode = (string) ($input['matchMode'] ?? 'contains');
        if (!in_array($mode, ['exact', 'contains', 'domain', 'ends_with'], true)) {
            throw new InvalidArgumentException('Invalid rule matchMode.');
        }
        $action = (string) ($input['action'] ?? 'quarantine');
        if (!in_array($action, ['allow', 'tag', 'quarantine'], true)) {
            throw new InvalidArgumentException('Invalid rule action.');
        }
        $pattern = mb_substr(strtolower(trim((string) ($input['pattern'] ?? ''))), 0, 320);
        if ($pattern === '') {
            throw new InvalidArgumentException('Rule pattern is required.');
        }
        $enabled = array_key_exists('isEnabled', $input) ? (bool) $input['isEnabled'] : true;

        $stmt = $this->pdo->prepare(
            'INSERT INTO spam_rules (name, is_enabled, priority, target_field, match_mode, pattern, action, hit_count, created_at, updated_at)
             VALUES (:name, :enabled, :prio, :tf, :mm, :pat, :act, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
        );
        $stmt->execute([
            'name' => $name,
            'enabled' => $enabled ? 1 : 0,
            'prio' => $priority,
            'tf' => $target,
            'mm' => $mode,
            'pat' => $pattern,
            'act' => $action,
        ]);

        return ['id' => (int) $this->pdo->lastInsertId(), 'name' => $name, 'priority' => $priority, 'targetField' => $target, 'matchMode' => $mode, 'pattern' => $pattern, 'action' => $action, 'isEnabled' => $enabled];
    }

    public function setRuleEnabled(int $ruleId, bool $enabled): bool
    {
        $stmt = $this->pdo->prepare('UPDATE spam_rules SET is_enabled = :en, updated_at = UTC_TIMESTAMP() WHERE id = :id');
        $stmt->execute(['en' => $enabled ? 1 : 0, 'id' => $ruleId]);
        return $stmt->rowCount() > 0;
    }

    public function deleteRule(int $ruleId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM spam_rules WHERE id = :id');
        $stmt->execute(['id' => $ruleId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Re-evaluates existing unpinned messages WITHOUT manual spam overrides and updates Spam state without deleting messages.
     *
     * @param array<string, mixed> $spamPolicy
     * @return array{scanned: int, quarantined: int, allowed: int, skippedManualOverride: int}
     */
    public function rescanExistingMessages(int $ownerId, array $spamPolicy): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, envelope_sender, sender_address, subject, text_body, html_sanitized, raw_headers, is_spam, is_pinned, spam_manual_override
             FROM messages
             WHERE owner_id = :owner_id
             ORDER BY id DESC
             LIMIT 1000'
        );
        $stmt->execute(['owner_id' => $ownerId]);

        $scanned = 0;
        $quarantined = 0;
        $allowed = 0;
        $skippedOverride = 0;

        $upd = $this->pdo->prepare(
            'UPDATE messages SET is_spam = :spam, spam_score = :score, spam_source = :src, spam_reason = :reason WHERE id = :id AND owner_id = :owner_id'
        );

        foreach ($stmt->fetchAll() as $row) {
            if ($row['spam_manual_override'] !== null) {
                $skippedOverride++;
                continue;
            }
            $scanned++;
            $bodyText = (string) ($row['text_body'] ?: strip_tags((string) ($row['html_sanitized'] ?? '')));
            $eval = $this->evaluate(
                (string) $row['envelope_sender'],
                (string) $row['sender_address'],
                (string) $row['subject'],
                $bodyText,
                (string) ($row['raw_headers'] ?? ''),
                $spamPolicy,
                null,
                null,
                false
            );

            $nextSpam = ($eval['isSpam'] && (int) $row['is_pinned'] === 0) ? 1 : 0;
            $upd->execute([
                'spam' => $nextSpam,
                'score' => $eval['score'],
                'src' => $eval['source'],
                'reason' => $eval['reason'] !== null ? mb_substr($eval['reason'], 0, 255) : null,
                'id' => (int) $row['id'],
                'owner_id' => $ownerId,
            ]);
            if ($nextSpam === 1) {
                $quarantined++;
            } elseif ((int) $row['is_spam'] === 1 && $nextSpam === 0) {
                $allowed++;
            }
        }

        return [
            'scanned' => $scanned,
            'quarantined' => $quarantined,
            'allowed' => $allowed,
            'skippedManualOverride' => $skippedOverride,
        ];
    }

    private function normalizeListPattern(string $entryType, string $rawPattern): string
    {
        $clean = ltrim(strtolower(trim($rawPattern)), '@.');
        if ($clean === '' || strlen($clean) > 320 || preg_match('/[\r\n\s]/', $clean) === 1) {
            throw new InvalidArgumentException('Invalid allow/block list pattern.');
        }

        if ($entryType === 'email') {
            if (!str_contains($clean, '@') || filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException('Invalid email address pattern.');
            }
            return $clean;
        }

        if (str_contains($clean, '@') || preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/', $clean) !== 1) {
            throw new InvalidArgumentException('Invalid domain pattern (example: example.org).');
        }
        return $clean;
    }

    private function extractDomain(string $email): string
    {
        $pos = strrpos($email, '@');
        return $pos !== false ? substr($email, $pos + 1) : '';
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return array{pattern: string, matchedOn: string}|null
     */
    private function matchListEntry(
        array $entries,
        string $listType,
        string $entryType,
        string $envSender,
        string $fromAddr,
        string $envDomain,
        string $fromDomain,
    ): ?array {
        foreach ($entries as $entry) {
            if ($entry['list_type'] !== $listType || $entry['entry_type'] !== $entryType) {
                continue;
            }
            $pat = (string) $entry['pattern'];
            $scope = (string) $entry['scope_field'];
            $subdomains = (int) $entry['include_subdomains'] === 1;

            if ($entryType === 'email') {
                if (($scope === 'both' || $scope === 'envelope_sender') && $envSender !== '' && $envSender === $pat) {
                    return ['pattern' => $pat, 'matchedOn' => 'envelope_sender'];
                }
                if (($scope === 'both' || $scope === 'from_header') && $fromAddr !== '' && $fromAddr === $pat) {
                    return ['pattern' => $pat, 'matchedOn' => 'from_header'];
                }
                continue;
            }

            if (($scope === 'both' || $scope === 'envelope_sender') && $this->domainMatches($envDomain, $pat, $subdomains)) {
                return ['pattern' => $pat, 'matchedOn' => 'envelope_sender'];
            }
            if (($scope === 'both' || $scope === 'from_header') && $this->domainMatches($fromDomain, $pat, $subdomains)) {
                return ['pattern' => $pat, 'matchedOn' => 'from_header'];
            }
        }

        return null;
    }

    private function domainMatches(string $candidate, string $pattern, bool $includeSubdomains): bool
    {
        if ($candidate === '' || $pattern === '') {
            return false;
        }
        if ($candidate === $pattern) {
            return true;
        }
        return $includeSubdomains && str_ends_with($candidate, '.' . $pattern);
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function doesRuleMatch(
        array $rule,
        string $envSender,
        string $fromAddr,
        string $subject,
        string $bodyText,
        string $rawHeaders,
    ): bool {
        $fieldVal = match ((string) $rule['target_field']) {
            'envelope_sender' => $envSender,
            'from_address' => $fromAddr,
            'subject' => mb_strtolower($subject),
            'body_text' => mb_strtolower($bodyText),
            'any_header_text' => mb_strtolower($rawHeaders),
            default => '',
        };

        $pat = mb_strtolower((string) $rule['pattern']);
        if ($fieldVal === '' || $pat === '') {
            return false;
        }

        return match ((string) $rule['match_mode']) {
            'exact' => trim($fieldVal) === $pat,
            'contains' => mb_strpos($fieldVal, $pat) !== false,
            'ends_with' => str_ends_with(trim($fieldVal), $pat),
            'domain' => $this->domainMatches($this->extractDomain(trim($fieldVal)), ltrim($pat, '@.'), true),
            default => false,
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadListEntriesSafe(): array
    {
        try {
            $stmt = $this->pdo->query('SELECT * FROM spam_list_entries ORDER BY id ASC');
            return $stmt !== false ? $stmt->fetchAll() : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadEnabledRulesSafe(): array
    {
        try {
            $stmt = $this->pdo->query('SELECT * FROM spam_rules WHERE is_enabled = 1 ORDER BY priority ASC, id ASC');
            return $stmt !== false ? $stmt->fetchAll() : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadAllRulesSafe(): array
    {
        try {
            $stmt = $this->pdo->query('SELECT * FROM spam_rules ORDER BY priority ASC, id ASC');
            return $stmt !== false ? $stmt->fetchAll() : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function incrementRuleHitCount(int $ruleId): void
    {
        try {
            $stmt = $this->pdo->prepare('UPDATE spam_rules SET hit_count = hit_count + 1 WHERE id = :id');
            $stmt->execute(['id' => $ruleId]);
        } catch (\Throwable) {
            // Optional counter under restricted ingest permissions
        }
    }
}
