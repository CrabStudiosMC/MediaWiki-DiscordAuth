<?php
// SPDX-License-Identifier: GPL-3.0-only
namespace MediaWiki\Extension\DiscordLogin;

use MediaWiki\Auth\AbstractPrimaryAuthenticationProvider;
use MediaWiki\Auth\AuthenticationRequest;
use MediaWiki\Auth\AuthenticationResponse;
use MediaWiki\User\UserRigorOptions;
use Wikimedia\Rdbms\IDBAccessObject;

final class DiscordProvider extends AbstractPrimaryAuthenticationProvider {
    public const KEY = 'DiscordLogin.identity';

    public function getAuthenticationRequests( $action, array $options ) {
        return [];
    }

    public function beginPrimaryAuthentication( array $reqs ) {
        $req = AuthenticationRequest::getRequestByClass( $reqs, VerifiedRequest::class );
        if ( !$req ) {
            return AuthenticationResponse::newAbstain();
        }
        $id = $req->discordId;
        $name = $req->username;
        $link = Links::byDiscord( $id );
        $uid = $this->findUser( $name );
        if ( $req->expectedUser === null ) {
            $allowed = $this->config->get( 'DiscordLoginAllowNewMembers' ) && !$link && !$uid &&
                $name === $this->userNameUtils->getCanonical( $name, UserRigorOptions::RIGOR_CREATABLE );
        } else {
            $allowed = $link && $uid === $req->expectedUser && (int)$link->dl_user === $uid;
        }
        if ( !$allowed || !Links::validId( $id ) ) {
            return AuthenticationResponse::newFail( wfMessage( 'discordlogin-conflict' ) );
        }
        $this->manager->setAuthenticationSessionData( self::KEY, $id );
        $this->manager->setAuthenticationSessionData( self::KEY . '.new', $req->expectedUser === null );
        return AuthenticationResponse::newPass( $name );
    }

    public function autoCreatedAccount( $user, $source ) {
        if ( $source === self::class ) {
            $id = $this->manager->getAuthenticationSessionData( self::KEY );
            if ( !$this->manager->getAuthenticationSessionData( self::KEY . '.new' )
                || !$id || !Links::bind( $user->getId(), $id, true )
            ) {
                throw new LinkConflict();
            }
        }
    }

    private function findUser( string $name ): int {
        return (int)Links::db()->newSelectQueryBuilder()->select( 'user_id' )->from( 'user' )
            ->where( [ 'user_name' => $name ] )->caller( __METHOD__ )->fetchField();
    }

    public function testUserExists( $username, $flags = IDBAccessObject::READ_NORMAL ) {
        $user = $this->findUser( (string)$username );
        return $user && Links::byUser( $user ) !== null;
    }

    public function providerRevokeAccessForUser( $username ) {
        $uid = $this->findUser( $username );
        $link = $uid ? Links::byUser( $uid ) : null;
        if ( $link ) {
            Links::remove( $uid, $link->dl_discord );
        }
    }

    public function providerAllowsAuthenticationDataChange( AuthenticationRequest $req, $checkData = true ) {
        return \StatusValue::newGood( 'ignored' );
    }

    public function providerChangeAuthenticationData( AuthenticationRequest $req ) {}

    public function accountCreationType() {
        return self::TYPE_NONE;
    }

    public function beginPrimaryAccountCreation( $user, $creator, array $reqs ) {
        return AuthenticationResponse::newAbstain();
    }
}
