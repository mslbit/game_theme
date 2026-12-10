<?php
/**
 * Copyright © Folix. All rights reserved.
 */
declare(strict_types=1);

namespace Folix\DiscordLogin\Plugin;

use Mageplaza\SocialLogin\Helper\Social;

/**
 * Register the Discord provider with Mageplaza Social Login.
 *
 * Mageplaza\SocialLogin\Helper\Social::getSocialTypesArray() returns a hardcoded
 * provider list, and setType() returns null for any key missing from it. That null
 * makes Controller/Social/Login forward to noroute and keeps the button from ever
 * rendering, so this list is the single gate for the whole flow.
 *
 * Everything downstream is already covered by hybridauth/hybridauth, which ships a
 * Discord OAuth2 adapter and resolves it by provider name whenever
 * Mageplaza\SocialLogin\Model\Social::getAdapter() returns null.
 */
class SocialTypesPlugin
{
    /**
     * Config path prefix for this provider: sociallogin/discord/*.
     */
    private const PROVIDER_KEY = 'discord';

    /**
     * Label shown on the sign-in button and passed to HybridAuth as the provider name.
     */
    private const PROVIDER_LABEL = 'Discord';

    /**
     * Append Discord to the supported social providers.
     *
     * @param Social $subject
     * @param array<string, string> $types
     * @return array<string, string>
     */
    public function afterGetSocialTypesArray(Social $subject, array $types): array
    {
        $types[self::PROVIDER_KEY] = self::PROVIDER_LABEL;

        return $types;
    }
}
