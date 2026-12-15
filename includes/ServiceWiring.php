<?php
// SPDX-License-Identifier: GPL-3.0-only
use MediaWiki\Extension\DiscordLogin\DiscordClient;
use MediaWiki\MediaWikiServices;

return [
    'DiscordLogin.Client' => static function ( MediaWikiServices $services ): DiscordClient {
        return new DiscordClient(
            $services->getMainConfig(),
            $services->getHttpRequestFactory()->createGuzzleClient()
        );
    }
];
