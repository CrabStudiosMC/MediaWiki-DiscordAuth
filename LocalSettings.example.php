<?php
defined( 'MEDIAWIKI' ) || exit;
// Copy the settings below into LocalSettings.php, without adding another opening PHP tag.

wfLoadExtension( 'DiscordLogin' );
$wgDiscordLoginClientId = (string)getenv( 'DISCORD_LOGIN_CLIENT_ID' );
$wgDiscordLoginClientSecret = (string)getenv( 'DISCORD_LOGIN_CLIENT_SECRET' );
$wgDiscordLoginGuildId = (string)getenv( 'DISCORD_LOGIN_GUILD_ID' );
$wgDiscordLoginRedirectUri = 'https://wiki.example.org/Special:DiscordLogin/callback';

$wgDiscordLoginRequireLinkForEditing = true;
$wgDiscordLoginDisableRegistration = false; // Set true to close standard MediaWiki registration.
// Set false during a migration if you want to pause new accounts.
$wgDiscordLoginAllowNewMembers = true;

$wgDiscordLoginButtonStyle = 'discord'; // discord, minimal or retro
$wgDiscordLoginRequiredRoles = []; // Any one of these Discord role IDs. Empty accepts all members.
$wgDiscordLoginInviteUrl = '';
$wgDiscordLoginAllowUnlink = true;
$wgDiscordLoginMembershipMaxAge = 0; // Seconds. Use 2592000 for 30 days.
