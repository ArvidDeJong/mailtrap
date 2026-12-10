<?php

namespace Darvis\Mailtrap\Console\Commands\Concerns;

use Darvis\Mailtrap\Support\MailtrapConfig;

/**
 * Resolves the account API token from --token, the config or the environment file, in that order.
 *
 * The environment file is read as a fallback because the installer may have just written the
 * token while a cached configuration still holds the old value.
 */
trait UsesApiToken
{
    use WritesEnvironment;

    protected function apiToken(): ?string
    {
        $token = $this->option('token');

        if (! is_string($token) || $token === '') {
            $token = MailtrapConfig::apiToken() ?: $this->environmentFile()->get('MAILTRAP_API_TOKEN');
        }

        return is_string($token) && $token !== '' ? $token : null;
    }
}
