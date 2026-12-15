<?php
// SPDX-License-Identifier: GPL-3.0-only
namespace MediaWiki\Extension\DiscordLogin;

use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

final class Links {
    private const TABLE = 'discordlogin_link';

    public static function db(): IDatabase {
        return MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
    }

    public static function validId( string $id ): bool {
        return (bool)preg_match( '/^[1-9][0-9]{16,19}$/D', $id );
    }

    public static function byUser( int $user ): ?object {
        return self::lookup( [ 'dl_user' => $user ] );
    }

    public static function byDiscord( string $id ): ?object {
        return self::lookup( [ 'dl_discord' => $id ] );
    }

    private static function lookup( array $where ): ?object {
        return self::db()->newSelectQueryBuilder()
            ->select( [ 'dl_user', 'dl_discord', 'dl_verified', 'dl_verified_at' ] )
            ->from( self::TABLE )->where( $where )->caller( __METHOD__ )->fetchRow() ?: null;
    }

    public static function expired( object $link ): bool {
        global $wgDiscordLoginMembershipMaxAge;
        return $wgDiscordLoginMembershipMaxAge > 0 &&
            (int)$link->dl_verified_at <= time() - $wgDiscordLoginMembershipMaxAge;
    }

    public static function verify( int $user, string $id ): bool {
        $db = self::db();
        $pair = [ 'dl_user' => $user, 'dl_discord' => $id ];
        $db->newUpdateQueryBuilder()->update( self::TABLE )
            ->set( [ 'dl_verified' => 1, 'dl_verified_at' => time() ] )
            ->where( $pair )->caller( __METHOD__ )->execute();
        // A second verification in the same second may report no changed rows.
        return $db->affectedRows() === 1 || self::lookup( $pair ) !== null;
    }

    public static function bind( int $user, string $id, bool $verified ): bool {
        if ( $user < 1 || !self::validId( $id ) ) {
            return false;
        }
        $db = self::db();
        $pair = [ 'dl_user' => $user, 'dl_discord' => $id ];
        // Unique in both directions. Never reassign a link on conflict.
        $db->newInsertQueryBuilder()->insertInto( self::TABLE )
            ->row( $pair + [ 'dl_verified' => (int)$verified, 'dl_verified_at' => $verified ? time() : 0 ] )->ignore()
            ->caller( __METHOD__ )->execute();
        if ( $db->affectedRows() === 1 ) {
            return true;
        }
        return $verified ? self::verify( $user, $id ) : self::lookup( $pair ) !== null;
    }

    public static function remove( int $user, string $id ): bool {
        $db = self::db();
        $db->newDeleteQueryBuilder()->deleteFrom( self::TABLE )
            ->where( [ 'dl_user' => $user, 'dl_discord' => $id ] )->caller( __METHOD__ )->execute();
        return $db->affectedRows() === 1;
    }
}
