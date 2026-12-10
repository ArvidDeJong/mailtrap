<?php

namespace Darvis\Mailtrap\Services;

use Darvis\Mailtrap\Support\MailtrapConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Shared transport for the Mailtrap account API (https://mailtrap.io/api/...).
 *
 * @see https://docs.mailtrap.io/developers/authentication
 */
abstract class MailtrapAccountApi
{
    public function __construct(protected string $token) {}

    /**
     * Hint added to the error message when Mailtrap answers 403.
     */
    abstract protected function forbiddenHint(): string;

    protected function request(): PendingRequest
    {
        return Http::baseUrl(MailtrapConfig::apiAccountUrl())
            ->withHeaders(['Api-Token' => $this->token])
            ->acceptJson()
            ->asJson()
            ->timeout(MailtrapConfig::apiTimeout());
    }

    protected function check(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }

        $errors = $response->json('errors') ?? $response->json('error') ?? $response->body();

        if (is_array($errors)) {
            $errors = collect($errors)->flatten()->implode(' ');
        }

        $hint = match ($response->status()) {
            401 => ' Check MAILTRAP_API_TOKEN.',
            403 => ' '.$this->forbiddenHint(),
            429 => ' Too many requests; wait a minute and try again.',
            default => '',
        };

        throw new RuntimeException("Mailtrap API returned {$response->status()}: {$errors}.{$hint}");
    }
}
