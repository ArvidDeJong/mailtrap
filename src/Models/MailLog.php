<?php

namespace Darvis\Mailtrap\Models;

use Darvis\Mailtrap\Support\EmailAddress;
use Darvis\Mailtrap\Support\MailtrapConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One row per recipient of an outgoing mail, kept up to date by Mailtrap webhook events.
 *
 * `status_code` is null while a mail is pending, "200" once sent and an SMTP-style
 * code (such as "550" for a blocked address) when it failed.
 *
 * @property int $id
 * @property string|null $message_id
 * @property string|null $sender
 * @property string $recipient
 * @property string $subject
 * @property string|null $status_code
 * @property string|null $error_message
 * @property Carbon|null $delivered_at First delivery event reported by Mailtrap.
 * @property Carbon|null $opened_at First open event reported by Mailtrap.
 * @property Carbon|null $clicked_at First click event reported by Mailtrap.
 * @property string|null $source_file
 * @property int|null $source_line
 * @property string|null $type Value of the X-Mail-Type header, or "webhook".
 * @property string|null $model Value of the X-Mail-Model header: a class name or morph alias.
 * @property int|null $model_id Value of the X-Mail-Model-ID header.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $related
 *
 * @method static Builder<static> successful()
 * @method static Builder<static> failed()
 * @method static Builder<static> pending()
 * @method static Builder<static> blocked()
 * @method static Builder<static> delivered()
 * @method static Builder<static> opened()
 * @method static Builder<static> clicked()
 * @method static Builder<static> forModel(string $model, ?int $modelId = null)
 * @method static Builder<static> toRecipient(string $email)
 * @method static Builder<static> fromSender(string $email)
 */
class MailLog extends Model
{
    use MassPrunable;

    public const STATUS_SENT = '200';

    public const STATUS_BLOCKED = '550';

    /**
     * Header through which Mailtrap accepts custom variables, and the variable
     * that carries the log's message id back in webhook events.
     */
    public const CUSTOM_VARIABLES_HEADER = 'X-MT-Custom-Variables';

    public const CUSTOM_VARIABLE = 'x_message_id';

    protected $fillable = [
        'message_id',
        'sender',
        'recipient',
        'subject',
        'status_code',
        'error_message',
        'delivered_at',
        'opened_at',
        'clicked_at',
        'source_file',
        'source_line',
        'type',
        'model',
        'model_id',
    ];

    protected $casts = [
        'delivered_at' => 'datetime',
        'opened_at' => 'datetime',
        'clicked_at' => 'datetime',
        'model_id' => 'integer',
        'source_line' => 'integer',
    ];

    /**
     * Create a MailLog entry with automatic source file and line tracking
     *
     * @param  array<string, mixed>  $data  The MailLog data
     */
    public static function createWithSource(array $data): static
    {
        [$data['source_file'], $data['source_line']] = static::callerOutsidePackage(
            debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)
        );

        // Generate unique message_id if not provided
        if (empty($data['message_id'])) {
            $prefix = match ((int) ($data['status_code'] ?? 0)) {
                400 => 'VALIDATION_ERROR_',
                500 => 'TRANSPORT_ERROR_',
                550 => 'BLOCKED_',
                default => 'ERROR_',
            };
            $data['message_id'] = $prefix.uniqid();
        }

        return static::query()->create($data);
    }

    /**
     * The first frame that belongs to the application: not in vendor/, not in this
     * package, and not the entry script. The package is called from an event
     * listener, so a fixed depth only ever finds Laravel's event dispatcher.
     *
     * @param  array<int, array<string, mixed>>  $backtrace
     * @return array{0: string|null, 1: int|null} File relative to base_path() and line, or nulls when there is no such frame (a queued mail, for example).
     */
    protected static function callerOutsidePackage(array $backtrace): array
    {
        $separator = DIRECTORY_SEPARATOR;
        $package = dirname(__DIR__).$separator;
        $basePath = base_path().$separator;
        $entryScripts = [base_path('artisan'), public_path('index.php')];

        foreach ($backtrace as $frame) {
            $file = $frame['file'] ?? null;

            if (! is_string($file)
                || str_contains($file, $separator.'vendor'.$separator)
                || str_starts_with($file, $package)
                || in_array($file, $entryScripts, true)) {
                continue;
            }

            return [
                str_starts_with($file, $basePath) ? substr($file, strlen($basePath)) : $file,
                isset($frame['line']) ? (int) $frame['line'] : null,
            ];
        }

        return [null, null];
    }

    /**
     * The model the mail was about, from the X-Mail-Model and X-Mail-Model-ID headers.
     *
     * @return MorphTo<Model, $this>
     */
    public function related(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'model', 'model_id');
    }

    /**
     * Logs older than logging.cleanup_after_days, for `php artisan model:prune`.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        $days = MailtrapConfig::cleanupAfterDays();

        return $days > 0
            ? static::where('created_at', '<', now()->subDays($days))
            : static::whereKey([]);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeSuccessful(Builder $query)
    {
        return $query->where('status_code', self::STATUS_SENT);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeFailed(Builder $query)
    {
        return $query->whereNotNull('status_code')
            ->where('status_code', '!=', self::STATUS_SENT);
    }

    /**
     * Mails handed to the mailer but not yet confirmed as sent.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('status_code');
    }

    /**
     * Mails stopped before sending because the recipient is blocked.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeBlocked(Builder $query): Builder
    {
        return $query->where('status_code', self::STATUS_BLOCKED);
    }

    /**
     * Mails Mailtrap reported as delivered.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeDelivered(Builder $query): Builder
    {
        return $query->whereNotNull('delivered_at');
    }

    /**
     * Mails Mailtrap reported as opened at least once.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOpened(Builder $query): Builder
    {
        return $query->whereNotNull('opened_at');
    }

    /**
     * Mails in which Mailtrap reported at least one click.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeClicked(Builder $query): Builder
    {
        return $query->whereNotNull('clicked_at');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForModel(Builder $query, string $model, ?int $modelId = null)
    {
        return $query->where('model', $model)
            ->when($modelId !== null, fn (Builder $query) => $query->where('model_id', $modelId));
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeToRecipient(Builder $query, string $email)
    {
        // Case-insensitive on every driver; rows keep the spelling the mail was sent with.
        return $query->whereRaw('lower(recipient) = ?', [EmailAddress::normalise($email)]);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeFromSender(Builder $query, string $email)
    {
        return $query->where('sender', $email);
    }
}
