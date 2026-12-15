# DiscordLogin

[![CI](https://github.com/CrabStudiosMC/MediaWiki-DiscordAuth/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/CrabStudiosMC/MediaWiki-DiscordAuth/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/CrabStudiosMC/MediaWiki-DiscordAuth?style=flat-square)](https://github.com/CrabStudiosMC/MediaWiki-DiscordAuth/releases/latest)
[![MediaWiki 1.45+](https://img.shields.io/badge/MediaWiki-1.45%2B-f6b73c?style=flat-square&logo=mediawiki&logoColor=white)](https://www.mediawiki.org/wiki/MediaWiki)
[![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/)
[![Discord OAuth2](https://img.shields.io/badge/Discord-OAuth2-5865F2?style=flat-square&logo=discord&logoColor=white)](https://discord.com/developers/applications)
[![GPL-3.0-only](https://img.shields.io/badge/licence-GPL--3.0--only-28764b?style=flat-square)](LICENSE)
[![GitHub stars](https://img.shields.io/github/stars/CrabStudiosMC/MediaWiki-DiscordAuth?style=flat-square&logo=github)](https://github.com/CrabStudiosMC/MediaWiki-DiscordAuth/stargazers)
[![GitHub issues](https://img.shields.io/github/issues/CrabStudiosMC/MediaWiki-DiscordAuth?style=flat-square&logo=github)](https://github.com/CrabStudiosMC/MediaWiki-DiscordAuth/issues)

Log in to MediaWiki with Discord and restrict editing to members of a Discord server. No bot required.

## Button styles

| `discord` (default) | `minimal` | `retro` |
| :---: | :---: | :---: |
| ![Discord](docs/images/header-discord.png) | ![Minimal](docs/images/header-minimal.png) | ![Retro](docs/images/header-retro.png) |

```php
$wgDiscordLoginButtonStyle = 'retro';
```

Retro uses Minecraftia when supplied by the wiki and falls back to monospace.

## Installation

1. [Download DiscordLogin.zip](https://github.com/CrabStudiosMC/MediaWiki-DiscordAuth/releases/latest/download/DiscordLogin.zip) and extract it into `extensions/`. Check that `extensions/DiscordLogin/extension.json` exists.
2. In the [Discord Developer Portal](https://discord.com/developers/applications), register the HTTPS URL of `Special:DiscordLogin/callback` under **OAuth2 → Redirects**.
3. Append [the example settings](LocalSettings.example.php) to `LocalSettings.php`, skipping the opening PHP tag. Use the same callback URL and supply the client ID, client secret and server ID through the environment.
4. From the MediaWiki root, run `php maintenance/run.php update --quick` after installation or upgrade.

## Configuration

| Setting | Default | Behaviour |
| --- | --- | --- |
| `$wgDiscordLoginButtonStyle` | `'discord'` | Sets the menu and login form buttons. |
| `$wgDiscordLoginRequiredRoles` | `[]` | Require at least one listed role ID. An empty list accepts all server members. |
| `$wgDiscordLoginInviteUrl` | `''` | Show non-members a `discord.gg` or `discord.com/invite` link. |
| `$wgDiscordLoginRequireLinkForEditing` | `true` | Require a verified link to edit, create, move or upload. |
| `$wgDiscordLoginMembershipMaxAge` | `0` | Seconds before editors must verify again. Zero disables expiry. |
| `$wgDiscordLoginDisableRegistration` | `false` | Set to `true` to close standard MediaWiki registration. Otherwise, existing wiki permissions apply. |
| `$wgDiscordLoginAllowNewMembers` | `true` | Allow new wiki accounts through Discord. |
| `$wgDiscordLoginAllowUnlink` | `true` | Let users with a wiki password unlink Discord. |

Discord login and linking check membership and roles. Password login does not refresh verification. With expiry enabled, older links without a timestamp need one fresh check. Administrators have the `discordlogin-bypass` editing right by default.

For manual account linking, run `php maintenance/run.php DiscordLogin:ManageDiscordLink --help`.
