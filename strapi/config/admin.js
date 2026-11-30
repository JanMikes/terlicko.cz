// Secrets must come from the environment in production (boot fails otherwise). The fallbacks
// below are LOCAL DEV ONLY (kept so existing local API tokens keep working); they are public.
// Until 2026-11-30 prod ran on them: admin JWTs were signed with a secret anyone could read on GitHub.
const required = (env, name, devFallback) => {
  const value = env(name);
  if (value) {
    return value;
  }
  // `npm run build` (admin panel, Docker build) loads this config without runtime secrets
  const isBuild = process.env.npm_lifecycle_event === 'build';
  if (env('NODE_ENV') === 'production' && !isBuild) {
    throw new Error(`${name} must be set in production`);
  }
  return devFallback;
};

module.exports = ({ env }) => ({
  auth: {
    secret: required(env, 'ADMIN_JWT_SECRET', '6022cb72a2adab1b01d9da9314c82c31'),
  },
  apiToken: {
    salt: required(env, 'API_TOKEN_SALT', 'someRandomLongString'),
  },
  transfer: {
    token: {
      salt: required(env, 'TRANSFER_TOKEN_SALT', 'anotherRandomLongString'),
    },
  },
  // Required since Strapi 5.44 - used to encrypt sensitive values Strapi stores
  // for the admin panel. Must stay stable, or already-encrypted values become
  // unreadable.
  secrets: {
    encryptionKey: env('ENCRYPTION_KEY'),
  },
});
