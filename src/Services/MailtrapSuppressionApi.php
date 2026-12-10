<?php

namespace Darvis\Mailtrap\Services;

use RuntimeException;

/**
 * Read-only client for the suppression list of a Mailtrap sending account.
 *
 * Mailtrap returns at most 1000 suppressions per request and pages with the
 * id of the last row (`last_id`). The API allows 10 requests a minute per account.
 *
 * @see https://docs.mailtrap.io/developers/email-sending/suppressions/list-suppressions
 */
class MailtrapSuppressionApi extends MailtrapAccountApi
{
    public const PATH = '/api/suppressions';

    /**
     * The most rows Mailtrap returns in one request.
     */
    public const PAGE_SIZE = 1000;

    /**
     * Pages fetched before giving up, so a misbehaving cursor cannot loop for ever.
     */
    public const MAX_PAGES = 50;

    /**
     * List suppressions, following the `last_id` cursor over every page.
     *
     * @param  array{email?: string|null, start_time?: string|null, end_time?: string|null}  $filters
     * @return array<int, array<string, mixed>>
     */
    public function all(array $filters = []): array
    {
        $query = array_filter($filters, fn (mixed $value): bool => is_string($value) && $value !== '');
        $rows = [];
        $lastId = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $batch = $this->check($this->request()->get(self::PATH, $lastId === null ? $query : [...$query, 'last_id' => $lastId]))->json();

            if (! is_array($batch)) {
                throw new RuntimeException('Mailtrap API returned an unexpected suppression list.');
            }

            $batch = array_values(array_filter($batch, 'is_array'));
            $added = 0;

            // Keyed by id, so a page that comes back unchanged adds nothing twice.
            foreach ($batch as $row) {
                $key = is_string($row['id'] ?? null) ? $row['id'] : 'row-'.count($rows);

                if (! isset($rows[$key])) {
                    $rows[$key] = $row;
                    $added++;
                }
            }

            $nextId = $batch === [] ? null : ($batch[array_key_last($batch)]['id'] ?? null);

            if (count($batch) < self::PAGE_SIZE || $added === 0 || ! is_string($nextId) || $nextId === $lastId) {
                return array_values($rows);
            }

            $lastId = $nextId;
        }

        return array_values($rows);
    }

    protected function forbiddenHint(): string
    {
        return 'The API token has no access to the suppressions of this account.';
    }
}
