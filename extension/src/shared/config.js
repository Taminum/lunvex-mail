// Build-time target configuration (overwritten per build target by extension/scripts/build.mjs)
export const EXT_CONFIG = Object.freeze({
    origin: 'https://temp.lunvex.uk',
    browserFamily: 'firefox',
    clientName: 'Lunvex Mail Companion',
    clientVersion: '1.0.0',
    isDevBuild: false,
    scopes: [
        'profile:read',
        'addresses:read',
        'addresses:create',
        'messages:read',
        'codes:read',
        'events:read',
    ],
});
