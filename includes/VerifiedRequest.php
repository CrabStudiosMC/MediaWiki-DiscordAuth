<?php
// SPDX-License-Identifier: GPL-3.0-only
namespace MediaWiki\Extension\DiscordLogin;

use MediaWiki\Auth\AuthenticationRequest;

// Internal only. Never advertised by getAuthenticationRequests or loaded from HTTP data.
final class VerifiedRequest extends AuthenticationRequest {
    public function __construct(
        public readonly string $discordId,
        public readonly ?int $expectedUser,
        string $name
    ) {
        $this->username = $name;
    }

    public function getFieldInfo() {
        return [];
    }

    public function loadFromSubmission( array $data ) {
        return false;
    }
}
