<?php
// SPDX-License-Identifier: GPL-3.0-only
// Offline contract test. No LocalSettings.php, database, account or network required.
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\DiscordLogin\DiscordClient;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

$root = getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 );
require "$root/vendor/autoload.php";
$configDir = is_dir( "$root/includes/Config" ) ? "Config" : "config";
foreach ( [ 'Config', 'MutableConfig', 'IterableConfig', 'HashConfig' ] as $class ) {
    require_once "$root/includes/$configDir/$class.php";
}
require_once __DIR__ . '/../includes/Links.php';
require_once __DIR__ . '/../includes/DiscordClient.php';

function check( bool $pass, string $message ): void {
    if ( !$pass ) {
        throw new RuntimeException( $message );
    }
}

$config = new HashConfig( [
    'DiscordLoginRequiredRoles' => [],
    'DiscordLoginGuildId' => '100000000000000001',
    'DiscordLoginClientId' => '100000000000000002',
    'DiscordLoginClientSecret' => 'fixture-only',
    'DiscordLoginRedirectUri' => 'https://wiki.example.org/Special:DiscordLogin/callback',
] );
$history = [];
$mock = new MockHandler();
$stack = HandlerStack::create( $mock );
$stack->push( Middleware::history( $history ) );
$discord = new DiscordClient( $config, new Client( [ 'handler' => $stack ] ) );
check( $discord->ready(), 'Example configuration' );
parse_str( parse_url( $discord->authorizeUrl( 'example-state' ), PHP_URL_QUERY ), $params );
check( $params['scope'] === 'identify guilds.members.read', 'Minimal scopes' );
check( $params['state'] === 'example-state' && !isset( $params['client_secret'] ), 'Authorization parameters' );
$token = new Response( 200, [], '{"access_token":"fixture"}' );
$profile = new Response( 200, [], '{"id":"100000000000000003","username":"Sample"}' );
$mock->append( $token, $profile, new Response( 200, [], '{"roles":[]}' ) );
$member = $discord->identify( 'test' );
check( $member['id'] === '100000000000000003', 'Role-free membership' );
check( $history[0]['request']->getMethod() === 'POST', 'Code exchange method' );
check( (string)$history[0]['request']->getUri() === 'https://discord.com/api/oauth2/token', 'Token URL' );
check( $history[2]['request']->getUri()->getPath() === '/api/v10/users/@me/guilds/100000000000000001/member',
    'Server membership path' );
check( $history[2]['request']->getHeaderLine( 'Authorization' ) === 'Bearer fixture', 'Member request' );
foreach ( [
    [ 404, '{}', 'discordlogin-not-member' ],
    [ 429, '{}', 'discordlogin-unavailable' ],
    [ 502, '{}', 'discordlogin-unavailable' ],
    [ 200, 'invalid', 'discordlogin-unavailable' ],
    [ 200, '{}', 'discordlogin-unavailable' ],
    [ 200, '{"roles":[],"user":{"id":"100000000000000004"}}', 'discordlogin-unavailable' ],
] as [ $status, $body, $expected ] ) {
    $mock->append( $token, $profile, new Response( $status, [], $body ) );
    try {
        $discord->identify( 'test' );
        throw new RuntimeException( "Unexpected success for $status $body" );
    } catch ( DomainException $e ) {
        check( $e->getMessage() === $expected, "Unexpected result for $status" );
    }
}
$role = (string)random_int( 100000000000000000, 999999999999999999 );
$otherRole = (string)random_int( 10000000000000000, 99999999999999999 );
$config->set( 'DiscordLoginRequiredRoles', [ $otherRole, $role ] );
$mock->append( $token, $profile, new Response( 200, [], json_encode( [ 'roles' => [ $role ] ] ) ) );
check( $discord->identify( bin2hex( random_bytes( 8 ) ) ) === $member, 'Any listed role qualifies' );
foreach ( [ [], [ (string)random_int( 1000000000000000000, PHP_INT_MAX ) ] ] as $roles ) {
    $mock->append( $token, $profile, new Response( 200, [], json_encode( [ 'roles' => $roles ] ) ) );
    try {
        $discord->identify( bin2hex( random_bytes( 8 ) ) );
        throw new RuntimeException( 'Accepted a member without a required role' );
    } catch ( DomainException $e ) {
        check( $e->getMessage() === 'discordlogin-role-required', 'Missing role' );
    }
}
$config->set( 'DiscordLoginClientSecret', '' );
check( !$discord->ready(), 'Reject missing configuration' );
echo "Discord client tests passed.\n";
