<?php
// SPDX-License-Identifier: GPL-3.0-only
namespace MediaWiki\Extension\DiscordLogin;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use MediaWiki\Config\Config;

final class DiscordClient {
    private const API = 'https://discord.com/api/v10';
    private const TOKEN = 'https://discord.com/api/oauth2/token';
    private const AUTH = 'https://discord.com/oauth2/authorize';

    public function __construct( private Config $config, private ClientInterface $http ) {}

    private function setting( string $key ): string {
        return trim( (string)$this->config->get( 'DiscordLogin' . $key ) );
    }

    public function ready(): bool {
        $uri = $this->setting( 'RedirectUri' );
        return Links::validId( $this->setting( 'ClientId' ) )
            && Links::validId( $this->setting( 'GuildId' ) )
            && $this->setting( 'ClientSecret' ) !== ''
            && filter_var( $uri, FILTER_VALIDATE_URL )
            && parse_url( $uri, PHP_URL_SCHEME ) === 'https'
            && parse_url( $uri, PHP_URL_FRAGMENT ) === null;
    }

    public function authorizeUrl( string $state ): string {
        return self::AUTH . '?' . http_build_query( [
            'client_id' => $this->setting( 'ClientId' ),
            'redirect_uri' => $this->setting( 'RedirectUri' ),
            'response_type' => 'code',
            'scope' => 'identify guilds.members.read',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986 );
    }

    private function json( string $method, string $url, array $options, bool $membership = false ): array {
        $response = $this->http->request( $method, $url, $options + [
            'connect_timeout' => 4, 'timeout' => 10, 'http_errors' => false, 'allow_redirects' => false,
        ] );
        if ( $membership && $response->getStatusCode() === 404 ) {
            throw new \DomainException( 'discordlogin-not-member' );
        }
        if ( $response->getStatusCode() !== 200 ) {
            throw new \DomainException( 'discordlogin-unavailable' );
        }
        $data = json_decode( (string)$response->getBody(), true, 32, JSON_THROW_ON_ERROR );
        if ( !is_array( $data ) ) {
            throw new \DomainException( 'discordlogin-unavailable' );
        }
        return $data;
    }

    /** Tokens live only for this request. No profile data is stored in the link table. */
    public function identify( string $code ): array {
        try {
            $token = $this->json( 'POST', self::TOKEN, [ 'form_params' => [
                'client_id' => $this->setting( 'ClientId' ),
                'client_secret' => $this->setting( 'ClientSecret' ),
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $this->setting( 'RedirectUri' ),
            ] ] );
            $access = $token['access_token'] ?? null;
            if ( !is_string( $access ) || $access === '' || preg_match( '/[\x00-\x20\x7f]/', $access ) ) {
                throw new \DomainException( 'discordlogin-unavailable' );
            }
            $options = [ 'headers' => [ 'Authorization' => 'Bearer ' . $access ] ];
            $person = $this->json( 'GET', self::API . '/users/@me', $options );
            $id = $person['id'] ?? null;
            if ( !is_string( $id ) || !Links::validId( $id ) || !empty( $person['bot'] ) ) {
                throw new \DomainException( 'discordlogin-unavailable' );
            }
            $guild = $this->setting( 'GuildId' );
            $member = $this->json( 'GET', self::API . "/users/@me/guilds/$guild/member", $options, true );
            // The guild member object may omit its nested user.
            if ( !is_array( $member['roles'] ?? null ) ||
                ( isset( $member['user'] ) && ( $member['user']['id'] ?? null ) !== $id )
            ) {
                throw new \DomainException( 'discordlogin-unavailable' );
            }
            $roles = $this->config->get( 'DiscordLoginRequiredRoles' );
            if ( $roles && !array_intersect( $roles, $member['roles'] ) ) {
                throw new \DomainException( 'discordlogin-role-required' );
            }
            return [ 'id' => $id, 'display' => (string)( $person['username'] ?? $id ) ];
        } catch ( GuzzleException | \JsonException | \InvalidArgumentException $e ) {
            throw new \DomainException( 'discordlogin-unavailable' );
        }
    }
}
