<?php
// SPDX-License-Identifier: GPL-3.0-only
namespace MediaWiki\Extension\DiscordLogin\Maintenance;

use MediaWiki\Extension\DiscordLogin\Links;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\User\UserRigorOptions;

$IP = getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 );
require_once "$IP/maintenance/Maintenance.php";

final class ManageDiscordLink extends Maintenance {
    public function __construct() {
        parent::__construct();
        $this->requireExtension( 'DiscordLogin' );
        $this->addDescription( 'Reserve or remove one Discord link. Dry run unless --apply is given.' );
        $this->addArg( 'name', 'Existing wiki username' );
        $this->addArg( 'discord-id', 'Discord user ID copied from the verified Discord profile' );
        $this->addOption( 'remove', 'Remove only the exact supplied pairing' );
        $this->addOption( 'apply', 'Write changes' );
    }

    public function execute() {
        $services = $this->getServiceContainer();
        $name = $services->getUserNameUtils()->getCanonical( $this->getArg( 0 ), UserRigorOptions::RIGOR_USABLE );
        $id = $this->getArg( 1 );
        $user = $name ? $services->getUserFactory()->newFromName( $name ) : null;
        if ( !$user || !$user->isNamed() || !Links::validId( $id ) ) {
            $this->fatalError( 'Supply a valid existing wiki username and a numeric Discord user ID.' );
        }
        $uid = $user->getId();
        $remove = $this->hasOption( 'remove' );
        $byName = Links::byUser( $uid );
        $byId = Links::byDiscord( $id );
        if ( $remove ) {
            if ( !$byName || $byName->dl_discord !== $id ) {
                $this->fatalError( 'No exact match to remove.' );
            }
        } elseif ( $byName || $byId ) {
            $this->fatalError( 'A link already exists. No accounts were reassigned.' );
        }
        $action = $remove ? 'Remove' : 'Reserve';
        $this->output( "$action link for $name (wiki ID $uid) and Discord ID $id.\n" );
        if ( !$this->hasOption( 'apply' ) ) {
            $this->output( "Dry run only. Verify both identities before repeating with --apply.\n" );
            return;
        }
        $ok = $remove ? Links::remove( $uid, $id ) : Links::bind( $uid, $id, false );
        if ( !$ok ) {
            $this->fatalError( 'Conflicting change. Check the current mapping.' );
        }
        $this->output( $remove ? "Link removed. Existing sessions were not revoked.\n" :
            "Reserved. The owner must log in with Discord to verify server membership.\n" );
    }
}

$maintClass = ManageDiscordLink::class;
require_once RUN_MAINTENANCE_IF_MAIN;
