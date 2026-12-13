# Public Release Checklist & Release Distribution Standard

## Permanent Policy: Release Distribution Standard

Every future public **Lunvex Mail** release must satisfy the following non-negotiable distribution requirements before a release tag or GitHub Release is published:

1. **Prebuilt Container Artifacts (`linux/amd64`):** Automated CI build, smoke tests, Trivy critical-vulnerability gate, SPDX SBOMs, SLSA build provenance attestations, and anonymous-pullable **GHCR** packages (`ghcr.io/taminum/lunvex-mail`, `ghcr.io/taminum/lunvex-mail-web`, `ghcr.io/taminum/lunvex-mail-postfix`) plus exported SHA-256 image digests (`docker-digests.txt` and `compose.release-lock.yml`).
2. **One-Command Installer & CLI Wrapper:** Clean `install.sh` (`--demo` + production + `--external-proxy` + `--dry-run`) and `deploy/bin/lunvex-mail` (`status`, `doctor`, `tls`, `backup`, `restore`, `update`, `rollback`, `uninstall`) verified on clean Ubuntu LTS (`24.04` / `26.04`) environments without manual dependency assembly.
3. **Self-Contained Checksummed Release Tarball:** Clean `dist/lunvex-mail-v<version>.tar.gz` + `SHA256SUMS.txt` (verified via Gitleaks and SHA-256 before `install.sh` pipe extraction), keeping `extension/` source self-buildable without hardcoded third-party domains or prebuilt `.xpi`/`.zip` artifacts.
4. **Verified Quick Start & Security Invariants:** Fresh end-to-end Quick Start validation, LMTP/Postfix delivery, CRUD-only `lunvex_app` + locked/revoked `lunvex_migrator`, isolated network boundaries, and zero regressions across PHP `8.3`/`8.5`, MariaDB `10.11`/`11.8`, and `extension/` tests.

---

## `v1.4.2` Release Gate Checklist (`One-Command Installation & Docker Distribution`)

1. **Distribution & Installer Readiness:**
   - Prebuilt GHCR multi-container workflow ([.github/workflows/docker-release.yml](../.github/workflows/docker-release.yml)) targeting `linux/amd64`, Trivy scan, SBOM/provenance attestations, anonymous GHCR pull, and digest lockfile generation.
   - Verified `install.sh` (`--demo`, production, `--external-proxy`, `--dry-run`, `--non-interactive`, conflict guards, SHA-256 release verification) and `lunvex-mail` CLI wrapper.
   - Untouched `v1.4.1` immutable release tag/archive and existing native deployment path ([docs/deployment.md](deployment.md)).
2. **License, Secrets & Hygiene:**
   - [LICENSE](../LICENSE) (`MIT`, `Copyright (c) 2026 Taminum`), [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md), [SECURITY.md](../SECURITY.md), and Gitleaks (`git` history + tree + archives) show zero secrets, `.env` values, or private infrastructure references.
3. **Verification Matrix (`v1.4.2`):**
   - `composer validate --strict`, PHP lint, PHPUnit Unit & Integration across PHP `8.3`/`8.5` × MariaDB `10.11`/`11.8`, Web JS syntax + EN/RU parity, `cd extension && npm test`.
   - Live container E2E: `--demo` bootstrap, Postfix -> internal LMTP (`ingest:2424`) dot-stuffing/oversize/truncation/parallelism, fail-closed `acme-bootstrap` HTTP `503` -> SHA-256 cert-watcher HTTPS reload, failed-migration `lunvex_migrator` DDL revoke+lock trap, `lunvex_app` CRUD-only grants, and internal network isolation.
   - Clean Ubuntu `24.04` & `26.04 LTS` VM `install.sh` tests (without preinstalled Docker).
   - **Pending Owner External Gate (when DNS/VPS is designated):** Live public MX port `25` inbound delivery and live Let's Encrypt ACME HTTP-01 issuance are verified explicitly before marking public `v1.4.2` GA.
