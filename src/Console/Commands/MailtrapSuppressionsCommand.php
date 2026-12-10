<?php

namespace Darvis\Mailtrap\Console\Commands;

use Carbon\CarbonImmutable;
use Darvis\Mailtrap\Console\Commands\Concerns\UsesApiToken;
use Darvis\Mailtrap\Services\MailtrapSuppressionApi;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Lists the suppression list of the Mailtrap sending account.
 *
 * Read-only on purpose: lifting a suppression needs an admin token, and Mailtrap
 * keeps one row per sending stream, so a lifted address can still be suppressed
 * on the other stream. That decision belongs in the dashboard.
 */
class MailtrapSuppressionsCommand extends Command
{
    use UsesApiToken;

    /**
     * Values of the `type` field, keyed by the slug accepted by --type.
     */
    public const TYPES = [
        'hard-bounce' => 'hard bounce',
        'manual-import' => 'manual import',
        'spam-complaint' => 'spam complaint',
        'unsubscription' => 'unsubscription',
    ];

    /**
     * Characters of the receiving server's answer shown in the table.
     */
    private const RESPONSE_WIDTH = 60;

    /**
     * @var string
     */
    protected $signature = 'mailtrap:suppressions
        {--email= : Only this address (exact match, case-insensitive)}
        {--type= : Only this reason: hard-bounce, spam-complaint, unsubscription or manual-import}
        {--stream= : Only this sending stream: transactional or bulk}
        {--since= : Only suppressions created at or after this date (for example 2026-10-01)}
        {--until= : Only suppressions created at or before this date}
        {--json : Print the rows as JSON instead of a table}
        {--token= : Mailtrap API token (defaults to MAILTRAP_API_TOKEN)}';

    /**
     * @var string
     */
    protected $description = 'List the addresses Mailtrap no longer sends to, with the reason and the answer of the receiving server';

    public function handle(): int
    {
        $type = $this->choiceOption('type', self::TYPES);
        $stream = $this->choiceOption('stream', ['transactional' => 'transactional', 'bulk' => 'bulk']);

        if ($type === false || $stream === false) {
            return self::FAILURE;
        }

        $since = $this->dateOption('since', endOfDay: false);
        $until = $this->dateOption('until', endOfDay: true);

        if ($since === false || $until === false) {
            return self::FAILURE;
        }

        $token = $this->apiToken();

        if ($token === null) {
            $this->components->error('No Mailtrap API token. Set MAILTRAP_API_TOKEN or pass --token.');

            return self::FAILURE;
        }

        $email = $this->option('email');

        try {
            $rows = (new MailtrapSuppressionApi($token))->all([
                'email' => is_string($email) ? trim($email) : null,
                'start_time' => $since,
                'end_time' => $until,
            ]);
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $rows = array_values(array_filter($rows, fn (array $row): bool => ($type === null || ($row['type'] ?? null) === $type)
            && ($stream === null || in_array($row['sending_stream'] ?? null, [$stream, 'any'], true))));

        if ($this->option('json')) {
            // Raw, so a server response like "<user@example.com>" is not read as a console style tag.
            $this->output->writeln((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        if ($rows === []) {
            $this->components->info('No suppressions found.');

            return self::SUCCESS;
        }

        $this->table(
            ['Created', 'Email', 'Type', 'Stream', 'Sender', 'Server response'],
            array_map(fn (array $row): array => [
                substr((string) ($row['created_at'] ?? ''), 0, 10),
                (string) ($row['email'] ?? ''),
                (string) ($row['type'] ?? ''),
                (string) ($row['sending_stream'] ?? ''),
                (string) ($row['message_sender_email'] ?? ''),
                OutputFormatter::escape(Str::limit(Str::squish((string) ($row['message_esp_response'] ?? '')), self::RESPONSE_WIDTH)),
            ], $rows),
        );

        $this->components->twoColumnDetail('Total', (string) count($rows));

        foreach (array_count_values(array_map(fn (array $row): string => (string) ($row['type'] ?? 'unknown'), $rows)) as $name => $count) {
            $this->components->twoColumnDetail(ucfirst((string) $name), (string) $count);
        }

        return self::SUCCESS;
    }

    /**
     * Read an option that must be one of the given slugs.
     *
     * @param  array<string, string>  $allowed  slug => API value
     * @return string|false|null The API value, null when the option is absent, false when it is invalid.
     */
    private function choiceOption(string $name, array $allowed): string|false|null
    {
        $value = $this->option($name);

        if (! is_string($value) || $value === '') {
            return null;
        }

        $slug = Str::slug($value);

        if (! isset($allowed[$slug])) {
            $this->components->error("--{$name} must be one of: ".implode(', ', array_keys($allowed)).'.');

            return false;
        }

        return $allowed[$slug];
    }

    /**
     * Read a date option as an ISO 8601 timestamp for the API.
     *
     * @return string|false|null The timestamp, null when the option is absent, false when it is invalid.
     */
    private function dateOption(string $name, bool $endOfDay): string|false|null
    {
        $value = $this->option($name);

        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            $date = CarbonImmutable::parse($value);
        } catch (Throwable) {
            $this->components->error("--{$name} is not a date: {$value}.");

            return false;
        }

        // A bare date means the whole day: --until=2026-10-22 includes that day.
        if ($endOfDay && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $date = $date->endOfDay();
        }

        return $date->toIso8601String();
    }
}
