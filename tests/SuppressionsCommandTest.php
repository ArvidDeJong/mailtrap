<?php

use Darvis\Mailtrap\Services\MailtrapSuppressionApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('manta_mailtrap.api.token', 'api-token');
});

/**
 * @return array<string, mixed>
 */
function suppression(string $email, string $type = 'hard bounce', string $stream = 'transactional', ?string $id = null): array
{
    return [
        'id' => $id ?? (string) Str::uuid(),
        'type' => $type,
        'created_at' => '2026-10-22T10:00:00Z',
        'email' => $email,
        'sending_stream' => $stream,
        'message_sender_email' => 'info@example.com',
        'message_esp_response' => "5.2.2 <{$email}>:   user is over quota",
    ];
}

it('lists the suppressions with the answer of the receiving server', function (): void {
    Http::fake(['mailtrap.io/api/suppressions*' => Http::response([
        suppression('full@icloud.com'),
        suppression('gone@example.com', 'unsubscription', 'bulk'),
    ])]);

    $this->artisan('mailtrap:suppressions')
        ->expectsOutputToContain('full@icloud.com')
        ->expectsOutputToContain('5.2.2 <full@icloud.com>: user is over quota')
        ->expectsOutputToContain('gone@example.com')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://mailtrap.io/api/suppressions')
        && $request->hasHeader('Api-Token', 'api-token'));
});

it('follows the last_id cursor until a page is not full', function (): void {
    $firstPage = array_map(fn (int $i): array => suppression("user{$i}@example.com", id: "id-{$i}"), range(1, MailtrapSuppressionApi::PAGE_SIZE));

    Http::fake(['mailtrap.io/api/suppressions*' => fn (Request $request) => isset($request->data()['last_id'])
        ? Http::response([suppression('last@example.com')])
        : Http::response($firstPage)]);

    $rows = (new MailtrapSuppressionApi('api-token'))->all();

    expect($rows)->toHaveCount(MailtrapSuppressionApi::PAGE_SIZE + 1)
        ->and($rows[array_key_last($rows)]['email'])->toBe('last@example.com');

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => ($request->data()['last_id'] ?? null) === 'id-'.MailtrapSuppressionApi::PAGE_SIZE);
});

it('stops without duplicates when Mailtrap returns the same full page again', function (): void {
    $page = array_map(fn (int $i): array => suppression("user{$i}@example.com", id: "id-{$i}"), range(1, MailtrapSuppressionApi::PAGE_SIZE));

    Http::fake(['mailtrap.io/api/suppressions*' => Http::response($page)]);

    $rows = (new MailtrapSuppressionApi('api-token'))->all();

    expect($rows)->toHaveCount(MailtrapSuppressionApi::PAGE_SIZE);
    Http::assertSentCount(2);
});

it('passes the address and dates to the API', function (): void {
    Http::fake(['mailtrap.io/api/suppressions*' => Http::response([])]);

    $this->artisan('mailtrap:suppressions', ['--email' => 'Someone@Example.com', '--since' => '2026-10-01', '--until' => '2026-10-22'])
        ->expectsOutputToContain('No suppressions found.')
        ->assertSuccessful();

    Http::assertSent(function (Request $request): bool {
        $query = $request->data();

        return $query['email'] === 'Someone@Example.com'
            && str_starts_with($query['start_time'], '2026-10-01T00:00:00')
            && str_starts_with($query['end_time'], '2026-10-22T23:59:59');
    });
});

it('filters on type and stream, counting a suppression for any stream in both', function (): void {
    Http::fake(['mailtrap.io/api/suppressions*' => Http::response([
        suppression('bounce-transactional@example.com'),
        suppression('bounce-bulk@example.com', stream: 'bulk'),
        suppression('bounce-any@example.com', stream: 'any'),
        suppression('unsubscribed@example.com', 'unsubscription', 'bulk'),
    ])]);

    $this->artisan('mailtrap:suppressions', ['--type' => 'hard-bounce', '--stream' => 'bulk', '--json' => true])
        ->expectsOutputToContain('bounce-bulk@example.com')
        ->expectsOutputToContain('bounce-any@example.com')
        ->doesntExpectOutputToContain('bounce-transactional@example.com')
        ->doesntExpectOutputToContain('unsubscribed@example.com')
        ->assertSuccessful();
});

it('refuses an unknown type, stream or date without calling Mailtrap', function (array $options): void {
    Http::fake();

    $this->artisan('mailtrap:suppressions', $options)->assertFailed();

    Http::assertNothingSent();
})->with([
    'type' => [['--type' => 'bounced']],
    'stream' => [['--stream' => 'promotional']],
    'date' => [['--since' => 'not a date']],
]);

it('fails without an API token', function (): void {
    Http::fake();
    config()->set('manta_mailtrap.api.token', null);

    $this->artisan('mailtrap:suppressions')
        ->expectsOutputToContain('No Mailtrap API token')
        ->assertFailed();

    Http::assertNothingSent();
});

it('explains a rejected token', function (int $status, string $hint): void {
    Http::fake(['mailtrap.io/api/suppressions*' => Http::response(['errors' => 'Unauthorized'], $status)]);

    $this->artisan('mailtrap:suppressions')
        ->expectsOutputToContain($hint)
        ->assertFailed();
})->with([
    'invalid token' => [401, 'Check MAILTRAP_API_TOKEN.'],
    'no access' => [403, 'no access to the suppressions'],
    'rate limit' => [429, 'wait a minute'],
]);
