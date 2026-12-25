# wp-soli-oidc-client-plugin

WordPress plugin that extends the OpenID Connect Generic (daggerhart) plugin to consume OIDC claims from the Soli Laravel identity provider.

## Purpose

This plugin handles the client side of the OIDC authentication flow:

1. **Role Sync** - Maps the `roles` array from provider claims to WordPress roles
2. **Assignments Sync** - Stores the `assignments` array in user meta
3. **Login Customizer** - SSO bypass, error retry button, login form hiding
4. **Settings** - Configurable provider logout URL
5. **Local_Login_Guard** - Password login, password reset and application passwords for administrators only; unlinked WooCommerce customers keep password login and reset
6. **Account_Linking** - Forces `link_existing_users` off; `SOLI_OIDC_CLIENT_ALLOW_ACCOUNT_LINKING` re-enables it, never for `manage_options` accounts

## Architecture

```
┌─────────────────────────────────────────────────────────────────┐
│                Laravel Soli Administration                       │
│                    (Identity Provider)                           │
│                                                                 │
│  /oauth/authorize  →  /oauth/token  →  /oauth/userinfo         │
│                                                                 │
│  Claims: { roles: ["editor"], assignments: [{...}] }            │
└──────────────────────────┬──────────────────────────────────────┘
                           │ OIDC Flow
                           ▼
┌─────────────────────────────────────────────────────────────────┐
│            WordPress Site (Client)                               │
│                                                                 │
│  ┌──────────────────────┐  ┌────────────────────────────────┐  │
│  │ daggerhart OIDC      │  │ wp-soli-oidc-client-plugin     │  │
│  │ (handles OIDC flow)  │→ │                                │  │
│  └──────────────────────┘  │ Role_Sync: roles[] → WP role   │  │
│                            │ Assignments_Sync: → user meta  │  │
│                            │ Login_Customizer: SSO bypass    │  │
│                            │ Settings: logout URL config     │  │
│                            └────────────────────────────────┘  │
└─────────────────────────────────────────────────────────────────┘
```

## Claim Formats

### Roles (from Laravel provider)

```json
{
  "roles": ["editor"]
}
```

- Array of WordPress role slugs
- The first value that exactly matches a grantable role becomes the user's WordPress role
- Grantable by default: `subscriber`, `contributor`, `author`, `editor`. Filter `soli_oidc_client_grantable_roles` changes the list
- A missing, non-array or empty claim, or one with no grantable value, removes all roles (no access)
- `administrator` is grantable only with `define( 'SOLI_OIDC_CLIENT_SYNC_ADMINISTRATOR', true );` or by adding it in the filter. Without that opt-in, a user who is a local administrator is left completely untouched: no role change, no assignments change

### Assignments (from Laravel provider)

```json
{
  "assignments": [
    {
      "onderdeel_id": 1,
      "onderdeel": "Harmonie orkest",
      "onderdeel_slug": "harmonie-orkest",
      "instrument_soort_id": 5,
      "instrument_soort": "Trompet",
      "instrument_familie": "Koperblazers"
    }
  ]
}
```

- Array of assignment objects with orchestra/instrument details
- `onderdeel_id` — Orchestra/group ID
- `onderdeel` — Orchestra/group name
- `onderdeel_slug` — URL-safe slug of the group name (Laravel `Str::slug`)
- `instrument_soort_id` — Instrument type ID
- `instrument_soort` — Instrument type name
- `instrument_familie` — Instrument family name (nullable)
- Stored in user meta (`soli_oidc_assignments`); a missing or non-array claim stores an empty array
- Available for themes and other plugins

## Plugin Structure

```
wp-soli-oidc-client-plugin/
├── wp-soli-oidc-client-plugin.php     # Main plugin file
├── updater.php                         # GitHub updater
├── uninstall.php                       # Cleanup options + user meta
├── readme.md                           # Version info for updater
├── includes/
│   ├── class-soli-oidc-client-dependency-checker.php
│   ├── class-soli-oidc-client-settings.php
│   ├── class-soli-oidc-client-role-sync.php
│   ├── class-soli-oidc-client-assignments-sync.php
│   ├── class-soli-oidc-client-login-customizer.php
│   ├── class-soli-oidc-client-local-login-guard.php
│   ├── class-soli-oidc-client-account-linking.php
│   └── class-soli-oidc-client-token-diagnostics.php
├── languages/
└── e2e/
    ├── sso-login.spec.js
    └── role-sync.spec.js
```

## Settings

| Option | Key | Description |
|--------|-----|-------------|
| Provider Logout URL | `soli_oidc_client_logout_url` | URL to clear provider session on errors |

Configure under **Settings > Soli OIDC Client** in WordPress admin.

The settings page also has an **Assignments Viewer**: pick a user to pretty-print their `soli_oidc_assignments` user meta (read-only, for debugging what synced at their last SSO login).

## User Meta

| Key | Description |
|-----|-------------|
| `soli_oidc_assignments` | Array of assignment objects from provider claims |

## Development Guidelines

### Coding Standards

- Namespace: `Soli\OidcClient`
- Function prefix: `soli_oidc_client_`
- Hook prefix: `soli_oidc_client_`
- Text domain: `soli-oidc-client`
- Constants: `SOLI_OIDC_CLIENT__*`

### Testing

```bash
# Start environment (includes OIDC client on 8904, provider on 8905)
npm run env:start

# Run tests
npm run test:e2e

# Run with browser visible
npm run test:e2e:headed
```

### Test Setup

The test environment uses:
- **Port 8904**: WordPress with daggerhart OIDC client + this plugin
- **Port 8905**: WordPress with OIDC server + `oidc-laravel-claims.php` mu-plugin

The client's `admin` is linked to the provider's `admin` by subject in `.wp-env-setup.sh`, because linking by e-mail is off. The test provider's tokens carry no `kid`, so JWKS verification cannot be exercised against it.

The `oidc-laravel-claims.php` mu-plugin on the test provider hooks into `oidc_user_claims` to return claims in the Laravel format (`roles` array, `assignments` array).
