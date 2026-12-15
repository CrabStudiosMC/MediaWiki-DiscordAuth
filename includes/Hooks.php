<?php
// SPDX-License-Identifier: GPL-3.0-only
namespace MediaWiki\Extension\DiscordLogin;

use MediaWiki\Auth\AuthenticationResponse;
use MediaWiki\Auth\AuthManager;
use MediaWiki\Context\RequestContext;
use MediaWiki\Html\Html;
use MediaWiki\SpecialPage\SpecialPage;

final class Hooks {
    public static function register(): void {
        global $wgGroupPermissions, $wgDiscordLoginDisableRegistration;
        if ( $wgDiscordLoginDisableRegistration ) {
            foreach ( $wgGroupPermissions as &$rights ) {
                unset( $rights['createaccount'] );
            }
            unset( $rights );
        }
        $wgGroupPermissions['*']['autocreateaccount'] = true;
    }

    public static function schema( $updater ): void {
        $db = $updater->getDB()->getType();
        $updater->addExtensionTable( 'discordlogin_link', __DIR__ . "/../sql/$db.sql" );
        $updater->addExtensionField( 'discordlogin_link', 'dl_verified_at', __DIR__ . '/../sql/add-verified-at.sql' );
    }

    public static function styles( $out, $skin ): void {
        $style = $out->getConfig()->get( 'DiscordLoginButtonStyle' );
        if ( !in_array( $style, [ 'discord', 'minimal', 'retro' ], true ) ) {
            $style = 'discord';
        }
        $out->addBodyClasses( 'discordlogin-' . $style );
        $out->addModuleStyles( 'ext.discordLogin.styles' );
    }

    public static function navigation( $skin, &$links ): void {
        $menu =& $links['user-menu'];
        if ( $skin->getConfig()->get( 'DiscordLoginDisableRegistration' ) ) {
            unset( $menu['createaccount'] );
        }
        $page = SpecialPage::getTitleFor( 'DiscordLogin' );
        if ( $skin->getUser()->isNamed() ) {
            $menu['discordlogin'] = [
                'icon' => 'discord',
                'text' => $skin->msg( 'discordlogin-menu' )->text(),
                'href' => $page->getLocalURL()
            ];
            return;
        }
        $title = $skin->getTitle();
        $params = $title && !$title->isSpecialPage() ? [ 'returnto' => $title->getPrefixedText() ] : [];
        foreach ( [ 'login', 'login-private' ] as $key ) {
            if ( isset( $menu[$key] ) ) {
                $menu[$key]['text'] = $skin->msg( 'discordlogin-login' )->text();
                $menu[$key]['href'] = $page->getLocalURL( $params );
                $menu[$key]['link-class'] = (array)( $menu[$key]['link-class'] ?? [] );
                $menu[$key]['link-class'][] = 'discordlogin-button';
            }
        }
    }

    public static function loginForm( $requests, $fieldInfo, &$fields, $action ): void {
        $context = RequestContext::getMain();
        if ( $action !== AuthManager::ACTION_LOGIN || $context->getUser()->isNamed() ) {
            return;
        }
        $returnTo = $context->getRequest()->getText( 'returnto' );
        $fields['discordlogin'] = [
            'type' => 'info',
            'raw' => true,
            'weight' => 105,
            'default' => Html::element( 'a', [
                'class' => 'discordlogin-button',
                'href' => SpecialPage::getTitleFor( 'DiscordLogin' )->getLocalURL(
                    $returnTo !== '' ? [ 'returnto' => $returnTo ] : []
                )
            ], $context->msg( 'discordlogin-login' )->text() )
        ];
    }

    public static function preferences( $user, &$preferences ): void {
        if ( !$user->isNamed() ) {
            return;
        }
        global $wgDiscordLoginAllowUnlink;
        $link = Links::byUser( $user->getId() );
        $subpage = false;
        $label = 'discordlogin-link';
        if ( $link?->dl_verified ) {
            if ( Links::expired( $link ) ) {
                $label = 'discordlogin-reverify';
                $subpage = 'verify';
            } elseif ( $wgDiscordLoginAllowUnlink ) {
                $label = 'discordlogin-unlink';
                $subpage = 'unlink';
            } else {
                $label = 'discordlogin-menu';
            }
        }
        $preferences['discordlogin'] = [
            'type' => 'info',
            'section' => 'personal/info',
            'label-message' => 'discordlogin-preferences-label',
            'raw' => true,
            'default' => (string)new \OOUI\ButtonWidget( [
                'href' => SpecialPage::getTitleFor( 'DiscordLogin', $subpage )->getLocalURL(),
                'label' => wfMessage( $label )->text()
            ] )
        ];
    }

    public static function permissions( $title, $user, $action, &$result ) {
        global $wgDiscordLoginRequireLinkForEditing, $wgDiscordLoginDisableRegistration;
        if ( $action === 'createaccount' && $wgDiscordLoginDisableRegistration ) {
            $result = [ 'discordlogin-closed' ];
            return false;
        }
        if ( !$wgDiscordLoginRequireLinkForEditing ||
            !in_array( $action, [ 'edit', 'upload', 'reupload', 'move', 'createpage', 'createtalk' ], true )
            || $user->isAllowed( 'discordlogin-bypass' )
        ) {
            return true;
        }
        $link = $user->isNamed() ? Links::byUser( $user->getId() ) : null;
        if ( !$link?->dl_verified ) {
            $result = [ 'discordlogin-link-required' ];
            return false;
        }
        if ( Links::expired( $link ) ) {
            $result = [ 'discordlogin-verification-required' ];
            return false;
        }
        return true;
    }

    // AuthManager resolves names after primary authentication. Verify the final
    // numeric identity again, including after a secondary challenge or rename.
    public static function verify( $user, &$response, $manager, $info ): bool {
        if ( $info['primaryId'] !== DiscordProvider::class ) {
            return true;
        }
        $id = $manager->getAuthenticationSessionData( DiscordProvider::KEY );
        if ( !$user || !$id || !Links::verify( $user->getId(), $id ) ) {
            $response = AuthenticationResponse::newFail( wfMessage( 'discordlogin-conflict' ) );
            return false;
        }
        return true;
    }
}
