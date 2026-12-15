<?php
// SPDX-License-Identifier: GPL-3.0-only
namespace MediaWiki\Extension\DiscordLogin;

use MediaWiki\Auth\AuthManager;
use MediaWiki\Auth\AuthenticationResponse;
use MediaWiki\Auth\LocalPasswordPrimaryAuthenticationProvider;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\User\UserRigorOptions;
use Wikimedia\Rdbms\IDatabase;

final class SpecialDiscordLogin extends SpecialPage {
    private const STATE = 'DiscordLogin.state';
    private const PENDING = 'DiscordLogin.pending';
    private const LIFETIME = 600;

    public function __construct( AuthManager $auth, private DiscordClient $discord ) {
        parent::__construct( 'DiscordLogin' );
        $this->setAuthManager( $auth );
    }

    public function doesWrites() {
        return true;
    }

    public function execute( $subPage ) {
        $this->setHeaders();
        $out = $this->getOutput();
        $out->setCdnMaxage( 0 );
        $out->enableClientCache( false );
        $out->setRobotPolicy( 'noindex,nofollow' );
        $out->addModuleStyles( 'codex-styles' );
        $this->getRequest()->response()->header( 'Referrer-Policy: no-referrer' );
        if ( $subPage === 'unlink' ) {
            $this->unlink();
            return;
        }
        if ( !$subPage && $this->getUser()->isNamed() ) {
            $link = Links::byUser( $this->getUser()->getId() );
            if ( $link?->dl_verified ) {
                $expired = Links::expired( $link );
                $out->addWikiMsg( $expired ? 'discordlogin-verification-required' : 'discordlogin-linked' );
                if ( $this->getConfig()->get( 'DiscordLoginAllowUnlink' ) ) {
                    $out->addHTML( Html::element( 'a', [
                        'href' => $this->getPageTitle( 'unlink' )->getLocalURL()
                    ], $this->msg( 'discordlogin-unlink' )->text() ) );
                }
                return;
            }
        }
        if ( !$this->discord->ready() ) {
            $this->notice( 'discordlogin-config' );
            return;
        }
        if ( $subPage === 'callback' ) {
            $this->callback();
        } elseif ( $subPage === 'finish' ) {
            $this->finish();
        } else {
            $this->start( $subPage === 'verify' );
        }
    }

    private function unlink(): void {
        $this->requireLogin();
        $user = $this->getUser();
        $out = $this->getOutput();
        if ( !$this->getConfig()->get( 'DiscordLoginAllowUnlink' ) ) {
            $out->addWikiMsg( 'discordlogin-unlink-disabled' );
            return;
        }
        $link = Links::byUser( $user->getId() );
        if ( !$link?->dl_verified || !$user->isAllowed( 'editmyprivateinfo' ) ) {
            $out->addWikiMsg( 'discordlogin-conflict' );
            return;
        }
        $password = $this->getAuthManager()->getAuthenticationProvider( LocalPasswordPrimaryAuthenticationProvider::class );
        if ( !$password?->testUserCanAuthenticate( $user->getName() ) ) {
            $out->addWikiMsg( 'discordlogin-password-required' );
            return;
        }
        if ( !$this->checkLoginSecurityLevel( 'ChangeCredentials' ) ) {
            return;
        }
        $salt = 'discordlogin-unlink-' . $link->dl_discord;
        $request = $this->getRequest();
        if ( $request->wasPosted() ) {
            $this->checkReadOnly();
            if ( !$user->matchEditToken( $request->getText( 'wpEditToken' ), $salt ) ) {
                $out->addWikiMsg( 'discordlogin-expired' );
                return;
            }
            $out->addWikiMsg( Links::remove( $user->getId(), $link->dl_discord )
                ? 'discordlogin-unlinked' : 'discordlogin-conflict' );
            return;
        }
        $out->addWikiMsg( 'discordlogin-unlink-confirm' );
        if ( $this->getConfig()->get( 'DiscordLoginRequireLinkForEditing' ) && !$user->isAllowed( 'discordlogin-bypass' ) ) {
            $out->addWikiMsg( 'discordlogin-unlink-editing' );
        }
        $out->addHTML( Html::rawElement( 'form', [
            'method' => 'post', 'action' => $this->getPageTitle( 'unlink' )->getLocalURL()
        ], Html::hidden( 'wpEditToken', $user->getEditToken( $salt ) ) .
            Html::element( 'button', [
                'type' => 'submit', 'class' => 'cdx-button cdx-button--weight-primary cdx-button--action-destructive'
            ], $this->msg( 'discordlogin-unlink' )->text() ) . ' ' .
            Html::element( 'a', [ 'href' => $this->getPageTitle()->getLocalURL() ], $this->msg( 'cancel' )->text() )
        ) );
    }

    private function start( bool $recheck ): void {
        if ( $recheck ) {
            $this->requireLogin();
        }
        $request = $this->getRequest();
        $user = $this->getUser();
        $uid = $user->isNamed() ? $user->getId() : 0;
        if ( $uid ) {
            if ( !$recheck && !$user->isAllowed( 'editmyprivateinfo' ) ) {
                $this->notice( 'discordlogin-auth-failed' );
                return;
            }
            $link = $recheck ? Links::byUser( $uid ) : null;
            if ( $recheck && !$link?->dl_verified ) {
                $this->notice( 'discordlogin-link-required' );
                return;
            }
            if ( !$recheck && !$this->checkLoginSecurityLevel( 'ChangeCredentials' ) ) {
                return;
            }
        }
        $session = $request->getSession();
        $state = bin2hex( random_bytes( 32 ) );
        $target = Title::newFromText( $request->getText( 'returnto' ) );
        if ( !$target || $target->getInterwiki() !== '' || $target->isSpecialPage() || !$target->canExist() ) {
            $target = Title::newMainPage();
        }
        $session->persist();
        $session->remove( self::PENDING );
        $session->setSecret( self::STATE, [
            'recheck' => $recheck ? $link->dl_discord : null,
            'state' => $state, 'uid' => $uid, 'expires' => time() + self::LIFETIME,
            'return' => $target->getPrefixedText(), 'guild' => $this->getConfig()->get( 'DiscordLoginGuildId' ),
        ] );
        $this->getOutput()->redirect( $this->discord->authorizeUrl( $state ) );
    }

    private function valid( $entry ): bool {
        $user = $this->getUser();
        return is_array( $entry ) && $entry['expires'] >= time()
            && $entry['uid'] === ( $user->isNamed() ? $user->getId() : 0 )
            && $entry['guild'] === $this->getConfig()->get( 'DiscordLoginGuildId' );
    }

    private function callback(): void {
        $request = $this->getRequest();
        $session = $request->getSession();
        $entry = $session->getSecret( self::STATE );
        if ( !$this->valid( $entry ) || !hash_equals( $entry['state'], $request->getText( 'state' ) ) ) {
            $this->notice( 'discordlogin-expired' );
            return;
        }
        $session->remove( self::STATE );
        $code = $request->getText( 'code' );
        if ( $code === '' || $request->getCheck( 'error' ) ) {
            $this->notice( 'discordlogin-cancelled' );
            return;
        }
        try {
            $identity = $this->discord->identify( $code );
        } catch ( \DomainException $error ) {
            $reason = $error->getMessage();
            $this->notice( in_array( $reason, [ 'discordlogin-not-member', 'discordlogin-role-required' ], true )
                ? $reason : 'discordlogin-unavailable' );
            return;
        }
        unset( $entry['state'] );
        $session->setSecret( self::PENDING, $entry + $identity + [ 'nonce' => bin2hex( random_bytes( 24 ) ) ] );
        // Discard the callback query before rendering any form or logging in.
        $this->getOutput()->redirect( $this->getPageTitle( 'finish' )->getLocalURL() );
    }

    private function finish(): void {
        $request = $this->getRequest();
        $session = $request->getSession();
        $pending = $session->getSecret( self::PENDING );
        if ( !$this->valid( $pending ) ) {
            $this->notice( 'discordlogin-expired' );
            return;
        }
        $id = $pending['id'];
        $uid = $pending['uid'];
        if ( isset( $pending['recheck'] ) ) {
            $session->remove( self::PENDING );
            $this->checkReadOnly();
            $link = Links::byUser( $uid );
            $ok = $pending['recheck'] === $id && $link?->dl_verified && $link->dl_discord === $id &&
                Links::verify( $uid, $id );
            $this->notice( $ok ? 'discordlogin-reverified' : 'discordlogin-conflict' );
            return;
        }
        $existing = Links::byDiscord( $id );
        if ( !$uid && $existing ) {
            $session->remove( self::PENDING );
            $user = MediaWikiServices::getInstance()->getUserFactory()->newFromId( (int)$existing->dl_user );
            if ( !$user->isNamed() ) {
                $this->notice( 'discordlogin-conflict' );
                return;
            }
            $this->authenticate( new VerifiedRequest( $id, (int)$existing->dl_user, $user->getName() ), $pending );
            return;
        }
        if ( $uid ) {
            $reserved = Links::byUser( $uid );
            if ( ( $existing && (int)$existing->dl_user !== $uid ) ||
                ( $reserved && $reserved->dl_discord !== $id )
            ) {
                $session->remove( self::PENDING );
                $this->notice( 'discordlogin-conflict' );
                return;
            }
        } elseif ( !$this->getConfig()->get( 'DiscordLoginAllowNewMembers' ) ) {
            $this->notice( 'discordlogin-paused' );
            return;
        }
        if ( !$request->wasPosted() ) {
            $this->form( $pending );
            return;
        }
        if ( !hash_equals( $pending['nonce'], $request->getText( 'confirmation' ) ) ) {
            $this->notice( 'discordlogin-expired' );
            return;
        }
        $this->checkReadOnly();
        if ( $uid ) {
            if ( !$this->getUser()->isAllowed( 'editmyprivateinfo' ) ) {
                $this->notice( 'discordlogin-auth-failed' );
                return;
            }
            $session->remove( self::PENDING );
            if ( !$this->checkLoginSecurityLevel( 'ChangeCredentials' ) ) {
                return;
            }
            $this->notice( Links::bind( $uid, $id, true ) ? 'discordlogin-linked' : 'discordlogin-conflict' );
            return;
        }
        $services = MediaWikiServices::getInstance();
        $name = $services->getUserNameUtils()->getCanonical(
            trim( $request->getText( 'wikiName' ) ), UserRigorOptions::RIGOR_CREATABLE
        );
        $candidate = $name ? $services->getUserFactory()->newFromName( $name ) : null;
        if ( !$candidate || $candidate->isRegistered() ) {
            $this->getOutput()->addWikiMsg( 'discordlogin-invalid-name' );
            $this->form( $pending );
            return;
        }
        $session->remove( self::PENDING );
        $this->authenticate( new VerifiedRequest( $id, null, $name ), $pending );
    }

    private function authenticate( VerifiedRequest $proof, array $pending ): void {
        $login = SpecialPage::getTitleFor( 'Userlogin' );
        $auth = $this->getAuthManager();
        if ( !$auth->canAuthenticateNow() ) {
            $this->notice( 'discordlogin-auth-failed' );
            return;
        }
        try {
            $begin = static fn () => $auth->beginAuthentication( [ $proof ], $login->getCanonicalURL() );
            // A simultaneous signup must roll back the new user if the unique link was taken.
            $response = $proof->expectedUser === null
                ? Links::db()->doAtomicSection( __METHOD__, $begin, IDatabase::ATOMIC_CANCELABLE )
                : $begin();
        } catch ( LinkConflict $e ) {
            $this->notice( 'discordlogin-conflict' );
            return;
        }
        $out = $this->getOutput();
        switch ( $response->status ) {
            case AuthenticationResponse::PASS:
                $auth->setRequestContextUserFromSessionUser();
                $session = $this->getRequest()->getSession();
                $session->resetToken( 'login' );
                $user = $session->getUser();
                $user->touch();
                $html = '';
                $this->getHookRunner()->onUserLoginComplete( $user, $html, true );
                if ( $html !== '' ) {
                    $out->addHTML( $html );
                }
                ( new \LoginHelper( $this->getContext() ) )->showReturnToPage(
                    $html === '' ? 'successredirect' : 'success', $pending['return']
                );
                break;
            case AuthenticationResponse::UI:
                $out->redirect( $login->getLocalURL( [
                    'authAction' => AuthManager::ACTION_LOGIN_CONTINUE, 'returnto' => $pending['return']
                ] ) );
                break;
            case AuthenticationResponse::REDIRECT:
                $out->redirect( $response->redirectTarget );
                break;
            default:
                $this->notice( 'discordlogin-auth-failed' );
        }
    }

    private function form( array $pending ): void {
        $out = $this->getOutput();
        $link = $pending['uid'] > 0;
        $out->addHTML( Html::element( 'p', [], $this->msg(
            $link ? 'discordlogin-link-text' : 'discordlogin-new-text',
            $pending['display'], $this->getUser()->getName()
        )->text() ) );
        if ( !$link ) {
            $this->fallback( true );
        }
        $html = Html::openElement( 'form', [
            'method' => 'post', 'action' => $this->getPageTitle( 'finish' )->getLocalURL()
        ] ) . Html::hidden( 'confirmation', $pending['nonce'] );
        if ( !$link ) {
            $name = $this->getRequest()->wasPosted()
                ? $this->getRequest()->getText( 'wikiName' )
                : MediaWikiServices::getInstance()->getUserNameUtils()->getCanonical(
                    $pending['display'] === $pending['id'] ? '' : $pending['display'],
                    UserRigorOptions::RIGOR_CREATABLE
                );
            $html .= Html::element( 'label', [ 'for' => 'wikiName' ], $this->msg( 'discordlogin-name' )->text() ) .
                Html::element( 'br' ) . Html::input( 'wikiName', $name ?: '', 'text', [
                    'id' => 'wikiName', 'required' => true, 'maxlength' => 255, 'autocomplete' => 'off',
                ] );
        }
        $html .= Html::rawElement( 'p', [], Html::element( 'button', [
            'type' => 'submit', 'class' => 'cdx-button cdx-button--weight-primary cdx-button--action-progressive'
        ], $this->msg( $link ? 'discordlogin-link' : 'discordlogin-create' )->text() ) );
        $out->addHTML( $html . Html::closeElement( 'form' ) );
    }

    private function fallback( bool $link = false ): void {
        $params = $link ? [ 'returnto' => $this->getPageTitle()->getPrefixedText() ] : [];
        $this->getOutput()->addHTML( Html::rawElement( 'p', [], Html::element( 'a', [
            'href' => SpecialPage::getTitleFor( 'Userlogin' )->getLocalURL( $params )
        ], $this->msg( $link ? 'discordlogin-existing' : 'discordlogin-fallback' )->text() ) ) );
    }

    private function notice( string $message ): void {
        $this->getOutput()->addWikiMsg( $message );
        if ( $message === 'discordlogin-reverified' ) {
            return;
        }
        if ( $message === 'discordlogin-not-member' ) {
            $invite = $this->getConfig()->get( 'DiscordLoginInviteUrl' );
            if ( preg_match( '~^https://(?:discord\.gg/|discord\.com/invite/)[a-zA-Z0-9_-]+/?$~D', $invite ) ) {
                $this->getOutput()->addHTML( Html::element( 'a', [
                    'href' => $invite, 'class' => 'cdx-button cdx-button--fake-button cdx-button--fake-button--enabled'
                ], $this->msg( 'discordlogin-join-server' )->text() ) );
            }
        }
        if ( !$this->getUser()->isNamed() ) {
            $this->fallback( $message === 'discordlogin-paused' );
        }
        if ( $message !== 'discordlogin-linked' && $message !== 'discordlogin-config' ) {
            $this->getOutput()->addHTML( Html::element( 'a', [
                'href' => $this->getPageTitle()->getLocalURL()
            ], $this->msg( 'discordlogin-retry' )->text() ) );
        }
    }
}
