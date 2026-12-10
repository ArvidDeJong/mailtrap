## darvis/mailtrap

This package hooks into every outgoing mail of the application. It is an unofficial package, not made or endorsed by Mailtrap. It validates recipients, logs each send to `mail_logs`, and updates those logs and the address verdicts from signed Mailtrap webhook events.

- Config lives under the key `manta_mailtrap` (file `config/manta_mailtrap.php`), not `mailtrap`.
- Before sending, To, Cc and Bcc recipients are checked. A recipient whose `EmailValidation` status is `blocked` aborts the whole send with `Symfony\Component\Mailer\Exception\TransportException`, unless `validation.block_invalid` is false. Catch that exception where a failed send must not break the request.
- Address verdicts in `Darvis\Mailtrap\Models\EmailValidation` use the constants `VALID`, `INVALID` and `BLOCKED`. `INVALID` comes from bounce, spam and reject events and does not stop sending. Only `BLOCKED` does, and it applies to the address, not its domain.
- Webhook events record when a mail was first delivered, opened and clicked in `delivered_at`, `opened_at` and `clicked_at` on the `MailLog`; filter with the `delivered()`, `opened()` and `clicked()` scopes. `status_code` stays `"200"` for these events.
- Link a mail to a domain model with headers, then query the log through the `MailLog` scopes instead of comparing `status_code` by hand:

@verbatim
<code-snippet name="Tag a mail and read its log" lang="php">
// In a Mailable
public function headers(): \Illuminate\Mail\Mailables\Headers
{
    return new \Illuminate\Mail\Mailables\Headers(text: [
        'X-Mail-Type' => 'invoice',
        'X-Mail-Model' => \App\Models\Invoice::class,
        'X-Mail-Model-ID' => (string) $this->invoice->id,
    ]);
}

use Darvis\Mailtrap\Models\MailLog;

MailLog::forModel(\App\Models\Invoice::class, $invoice->id)->failed()->get();
$log->related; // the Invoice
</code-snippet>
@endverbatim

- Setup and checks: `php artisan mailtrap:install` (interactive setup wizard: migrations, API token, Mailtrap SMTP with sender name, webhook, validation, log retention, inbox, test mail; flag-driven with `--no-interaction`), `php artisan mailtrap:webhook` (creates the webhook and writes `MAILTRAP_WEBHOOK_SECRET`), `php artisan mailtrap:test you@example.com` (exit code 0 when the mail went out), `php artisan mailtrap:suppressions` (read-only list of the addresses Mailtrap no longer sends to, with the answer of the receiving server; `--email`, `--type`, `--stream`, `--since`, `--until`, `--json`).
- A log with status `200` does not prove the mail arrived: Mailtrap drops mail to an address on its own suppression list (hard bounce, spam complaint, unsubscription). That list is at Mailtrap, not in `email_validations`, and is shared by every site on the account. Check it with `mailtrap:suppressions`; lift a suppression only in the Mailtrap dashboard, and never one with a `5.1.1` (user unknown) response.
- Mailtrap needs two different tokens. `MAIL_PASSWORD` (with `MAIL_USERNAME=api`) is the **sending domain** token: Sending Domains → Integration. `MAILTRAP_API_TOKEN` is an **account** token, used to create the webhook (needs Admin access) and to list suppressions (read access is enough). Never reuse one for the other. `MAILTRAP_WEBHOOK_SECRET` is the webhook's signing secret, not a token.
- The inbox page (`/mailtrap`, only with Livewire and Flux) is guarded by the `viewMailtrap` gate, like Horizon. Without a gate in the host application it only opens in the `local` environment and answers 403 everywhere else. Define it in `AppServiceProvider::boot()` with a nullable user, otherwise guests are refused before the gate runs. `MAILTRAP_UI_MIDDLEWARE` (for example `web,auth`) runs before the gate; don't treat a login alone as enough protection.

@verbatim
<code-snippet name="Allow staff to open the inbox" lang="php">
use App\Models\User;
use Illuminate\Support\Facades\Gate;

Gate::define('viewMailtrap', fn (?User $user) => $user?->is_admin === true);
</code-snippet>
@endverbatim

- The webhook `POST /api/webhooks/mailtrap` rejects unsigned calls with 403, and it also does that while no secret is set. After changing `.env`, run `php artisan config:cache` again on servers with a cached config.
- To react to mail events, listen for `Darvis\Mailtrap\Events\MailBlocked` (before a blocked send is aborted) or `Darvis\Mailtrap\Events\MailtrapEventReceived` (every webhook event, including `unsubscribe`, which the package itself ignores). Don't add a second webhook route for this.
- Outgoing mail gets an `X-MT-Custom-Variables` header containing `x_message_id`. When you set your own custom variables, add them to that JSON; don't replace the header.
- `Darvis\Mailtrap\Services\MailtrapService` and `app('mailtrap')` are deprecated; use `EmailValidation::validateEmail()` instead.
