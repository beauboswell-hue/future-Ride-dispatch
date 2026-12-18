<?php

namespace App\Services\Drivers;

use App\Observers\OrderObserver;
use Fleetbase\FleetOps\Exceptions\ProfileIdentityConflictException;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\NavigatorController;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Support\ProfileAccountManager;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\User;
use Fleetbase\Services\SmsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Driver onboarding for the MCP tools `create_driver` and `send_navigator_magic_link`.
 *
 * Drivers are created the way Fleet-Ops' own DriverController does it: ProfileAccountManager
 * resolves or creates the login account (type `driver`, role Driver, no invite) and a Driver
 * profile is attached. Navigator logs in by SMS code with an exact match on users.phone, so the
 * phone is always stored in E.164 form.
 *
 * The onboarding link is Fleet-Ops' signed `int/v1/fleet-ops/navigator/link-app` URL (30 minutes,
 * HMAC of the expiry with APP_KEY). Opened on the phone, it redirects by User-Agent to
 * `intent://configure?…#Intent;scheme=flbnavigator;package=io.fleetbase.navigator;end` (Android)
 * or `flbnavigator://configure?…` (iOS), so the SMS only ever carries an HTTPS link.
 */
class DriverOnboarding
{
    public const PLAY_STORE_URL = 'https://play.google.com/store/apps/details?id=io.fleetbase.navigator';
    public const APP_STORE_URL  = 'https://apps.apple.com/app/fleetbase-navigator/id1554208255';
    public const PLATFORMS      = ['auto', 'ios', 'android'];

    /** Magic-link texts per destination number per hour, on top of the platform SMS guard. */
    public const LINKS_PER_PHONE_PER_HOUR = 3;

    public function __construct(protected string $companyUuid)
    {
    }

    /**
     * E.164 for a US/Canada number given in any common format (10 digits, 1 + 10 digits) or any
     * number already written with a leading "+" and country code. Null when it can't be one.
     */
    public static function normalizePhone(mixed $phone): ?string
    {
        if (!is_string($phone) && !is_int($phone)) {
            return null;
        }
        $raw = trim((string) $phone);
        if ($raw === '' || preg_match('/[a-z]/i', $raw)) {
            return null; // letters (an extension, "TBD", …): not a mobile number we can text
        }
        $plus   = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $digits = preg_replace('/\D+/', '', $raw);
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        }

        if (!$plus) {
            if (strlen($digits) === 10) {
                $digits = '1' . $digits;
            } elseif (!(strlen($digits) === 11 && $digits[0] === '1')) {
                return null;
            }
        }

        if (!preg_match('/^[1-9]\d{7,14}$/', $digits)) {
            return null;
        }
        // NANP: area code and exchange can't start with 0 or 1.
        if ($digits[0] === '1' && (strlen($digits) !== 11 || !preg_match('/^1[2-9]\d{2}[2-9]\d{6}$/', $digits))) {
            return null;
        }

        return '+' . $digits;
    }

    /** +1 888-866-9741 style, for message text. */
    public static function displayPhone(string $e164): string
    {
        return preg_match('/^\+1(\d{3})(\d{3})(\d{4})$/', $e164, $m) ? "+1 {$m[1]}-{$m[2]}-{$m[3]}" : $e164;
    }

    /** +1******9741: for logs and tool output that may be logged by the client. */
    public static function maskPhone(string $e164): string
    {
        return strlen($e164) > 6 ? substr($e164, 0, 2) . str_repeat('*', strlen($e164) - 6) . substr($e164, -4) : '****';
    }

    // ================================================================ create_driver

    /**
     * Validate create_driver arguments. Returns [values, errors]; errors are field => message.
     */
    public static function validateCreate(array $args): array
    {
        $errors = [];
        $values = [];

        $name = is_string($args['name'] ?? null) ? trim(preg_replace('/\s+/', ' ', $args['name'])) : '';
        if ($name === '') {
            $errors['name'] = 'name is required.';
        } elseif (mb_strlen($name) > 255) {
            $errors['name'] = 'name must be at most 255 characters.';
        }
        $values['name'] = $name;

        if (!isset($args['phone']) || (is_string($args['phone']) && trim($args['phone']) === '')) {
            $errors['phone'] = 'phone is required.';
        } elseif (!($values['phone'] = static::normalizePhone($args['phone']))) {
            $errors['phone'] = 'phone must be a mobile number such as +12015550123 or (201) 555-0123.';
        }

        $email = $args['email'] ?? null;
        if ($email !== null && !is_string($email)) {
            $errors['email'] = 'email must be a string.';
        } elseif (is_string($email) && trim($email) !== '') {
            $email = strtolower(trim($email));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
                $errors['email'] = 'email is not a valid email address.';
            } else {
                $values['email'] = $email;
            }
        }

        $notes = $args['notes'] ?? null;
        if ($notes !== null && !is_string($notes)) {
            $errors['notes'] = 'notes must be a string.';
        } elseif (is_string($notes) && trim($notes) !== '') {
            if (mb_strlen(trim($notes)) > 2000) {
                $errors['notes'] = 'notes must be at most 2000 characters.';
            } else {
                $values['notes'] = trim($notes);
            }
        }

        return [$values, $errors];
    }

    /**
     * Active, non-deleted account whose phone is this number in any stored format. Many older
     * rows are not E.164, so the comparison is on digits.
     */
    public function findUserByPhone(string $e164): ?User
    {
        $exact = User::where('phone', $e164)->whereNull('deleted_at')->withoutGlobalScopes()->first();
        if ($exact) {
            return $exact;
        }

        return User::whereNull('deleted_at')->withoutGlobalScopes()
            ->where('phone', 'like', '%' . substr($e164, -4))
            ->get()
            ->first(fn (User $u) => static::normalizePhone($u->phone) === $e164);
    }

    public function findDriverForUser(User $user): ?Driver
    {
        return Driver::withoutGlobalScopes()
            ->where(['user_uuid' => $user->uuid, 'company_uuid' => $this->companyUuid])
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * @return array tool payload: driver_id, name, phone, status (created|already_exists), message, …
     *
     * @throws ProfileIdentityConflictException when the phone/email belongs to an account that can't be a driver here
     */
    public function createDriver(array $values, string $caller, bool $dryRun = false, string $via = 'mcp', ?string $actorUuid = null): array
    {
        $phone = $values['phone'];

        $existingUser = $this->findUserByPhone($phone);
        if ($existingUser && ($driver = $this->findDriverForUser($existingUser))) {
            $loginReady = $existingUser->phone === $phone && $existingUser->status !== 'inactive';

            return [
                'driver_id'       => $driver->public_id,
                'name'            => $existingUser->name,
                'phone'           => $phone,
                'status'          => 'already_exists',
                'sms_login_ready' => $loginReady,
                'message'         => "A driver with this phone number is already registered ({$existingUser->name}, {$driver->public_id}). Nothing was changed."
                    . ($loginReady ? '' : ($existingUser->status === 'inactive'
                        ? ' Their Navigator login is deactivated; reactivate it in the console before onboarding.'
                        : ' Their phone is stored as "' . $existingUser->phone . '", not E.164, so Navigator SMS login will not find them until it is corrected in the console.')),
            ];
        }

        // Same checks Fleet-Ops runs: a staff account of this company or an existing driver account is
        // linked; any other owner of this phone/email is a conflict. Throws before anything is written.
        $lookup = ProfileAccountManager::lookup($this->companyUuid, 'driver', $values['email'] ?? null, $phone);
        if ($lookup['conflict']) {
            throw new ProfileIdentityConflictException($lookup['conflict'], 'phone');
        }

        if ($dryRun) {
            $linkNote = $lookup['account']
                ? 'A ' . ($lookup['staff'] ? 'team member' : 'driver') . ' account with this ' . ($lookup['account']->phone && static::normalizePhone($lookup['account']->phone) === $phone ? 'phone' : 'email') . ' exists and would be linked.'
                : null;

            return array_filter([
                'driver_id' => null,
                'name'      => $values['name'],
                'phone'     => $phone,
                'status'    => 'dry_run',
                'link_note' => $linkNote,
                'message'   => 'Dry run: the details are valid and no driver has this phone number. Nothing was created.' . ($linkNote ? " {$linkNote}" : ''),
            ], fn ($v, $k) => $v !== null || $k === 'driver_id', ARRAY_FILTER_USE_BOTH);
        }

        $driver = DB::transaction(function () use ($values, $phone, $caller, $via, $actorUuid) {
            $user = ProfileAccountManager::resolveForProfile(
                $this->companyUuid,
                'driver',
                $values['name'],
                $values['email'] ?? null,
                $phone,
                ['status' => 'active']
            );

            // A linked existing account keeps its own phone; make sure SMS login can match it.
            if (ProfileAccountManager::isManagedAccount($user) && $user->phone !== $phone && static::normalizePhone($user->phone) === $phone) {
                $user->forceFill(['phone' => $phone])->save();
            }

            return Driver::create([
                'company_uuid' => $this->companyUuid,
                'user_uuid'    => $user->uuid,
                'slug'         => $user->slug,
                'location'     => new Point(0, 0),
                'status'       => 'active',
                'meta'         => array_filter([
                    'notes'         => $values['notes'] ?? null,
                    'onboarded_via'      => $via,
                    'onboarded_by'       => $caller,
                    'onboarded_by_uuid'  => $actorUuid,
                ]),
            ]);
        });

        $driver->load('user');
        Log::info("[{$via}] driver created", ['caller' => $caller, 'driver' => $driver->public_id, 'phone' => static::maskPhone($phone)]);

        return [
            'driver_id'       => $driver->public_id,
            'name'            => $driver->user->name ?? $values['name'],
            'phone'           => $phone,
            'status'          => 'created',
            'sms_login_ready' => true,
            'message'         => "Driver {$values['name']} was created ({$driver->public_id}) and can sign in to the Navigator app with this phone number by SMS code."
                . ' Next: text them the Navigator app setup link.',
        ];
    }

    // ================================================================ send_navigator_magic_link

    /**
     * The signed link-app URL Fleet-Ops' console QR code uses, on the API host, valid for 30 minutes.
     *
     * @return array{url: string, expires: int}
     */
    public static function signedLinkAppUrl(): array
    {
        $expires = now()->addMinutes(NavigatorController::LINK_TTL_MINUTES)->getTimestamp();
        $base    = rtrim((string) config('app.url'), '/') . '/int/v1/fleet-ops/navigator/link-app';

        return [
            'url'     => $base . '?' . http_build_query(['expires' => $expires, 'signature' => NavigatorController::linkSignature($expires)]),
            'expires' => $expires,
        ];
    }

    /** The link with its signature cut to its first 6 characters, safe for logs and tool output. */
    public static function maskLink(string $url): string
    {
        return preg_replace_callback('/(signature=)([0-9a-f]+)/i', fn ($m) => $m[1] . substr($m[2], 0, 6) . '…[masked]', $url);
    }

    public static function buildSms(string $firstName, string $link, string $platform): string
    {
        $from  = static::displayPhone(OrderObserver::FROM_PHONE_NUMBER);
        $stores = match ($platform) {
            'ios'     => "iPhone: " . static::APP_STORE_URL,
            'android' => "Android: " . static::PLAY_STORE_URL,
            default   => "iPhone: " . static::APP_STORE_URL . "\nAndroid: " . static::PLAY_STORE_URL,
        };
        $hello = $firstName !== '' ? "Hi {$firstName}, welcome" : 'Welcome';

        return "{$hello} to Future Limo! Set up the Navigator driver app:\n"
            . "1) If you don't have it yet, install it:\n{$stores}\n"
            . "2) On this phone, tap to connect the app to Future Limo:\n{$link}\n"
            . "This link expires in " . NavigatorController::LINK_TTL_MINUTES . " minutes.\n"
            . "3) Sign in with this phone number. Your 6-digit login code will come by text from {$from}.";
    }

    public static function limiterKey(string $phone): string
    {
        return 'mcp-navigator-link:' . $phone;
    }

    /** Setup texts this number can still get this hour (shared by MCP and Ask AI). */
    public static function linksRemaining(string $phone): int
    {
        return RateLimiter::remaining(static::limiterKey($phone), static::LINKS_PER_PHONE_PER_HOUR);
    }

    /**
     * @return array [payload, error]: error is a user-facing string when nothing was sent
     */
    public function sendMagicLink(string $phone, string $platform, string $caller, bool $dryRun = false): array
    {
        $user   = $this->findUserByPhone($phone);
        $driver = $user ? $this->findDriverForUser($user) : null;
        if (!$driver) {
            return [['error' => 'driver_not_found', 'phone' => $phone], 'No driver with this phone number is registered at Future Limo. Create the driver first.'];
        }
        if ($user->status === 'inactive') {
            return [['error' => 'login_deactivated', 'phone' => $phone, 'driver_id' => $driver->public_id], "{$user->name}'s Navigator login is deactivated. Reactivate it in the dispatch console first."];
        }

        $warnings = [];
        if ($user->phone !== $phone) {
            $warnings[] = 'This driver\'s phone is stored as "' . $user->phone . '", not E.164, so the app\'s SMS login will not find them until it is corrected in the console.';
        }

        $link      = static::signedLinkAppUrl();
        $firstName = trim(explode(' ', trim((string) $user->name))[0] ?? '');
        $text      = static::buildSms($firstName, $link['url'], $platform);
        $preview   = static::maskLink($link['url']);
        $payload   = [
            'sent'               => false,
            'twilio_sid'         => null,
            'phone'              => $phone,
            'driver_id'          => $driver->public_id,
            'driver_name'        => $user->name,
            'platform'           => $platform,
            'expires_in_minutes' => NavigatorController::LINK_TTL_MINUTES,
            'expires_at'         => date(DATE_ATOM, $link['expires']),
            'link_preview'       => $preview,
            'from'               => OrderObserver::FROM_PHONE_NUMBER,
        ];
        if ($warnings) {
            $payload['warnings'] = $warnings;
        }

        if ($dryRun) {
            $payload['dry_run']         = true;
            $payload['message_preview'] = str_replace($link['url'], $preview, $text);
            $payload['message_length']  = mb_strlen($text);

            return [$payload, null];
        }

        if (!filled(config('twilio.twilio.connections.twilio.sid')) || !filled(config('twilio.twilio.connections.twilio.token'))) {
            return [$payload + ['error' => 'sms_not_configured'], 'Twilio is not configured on the server, so no text was sent.'];
        }

        $limiterKey = static::limiterKey($phone);
        if (RateLimiter::tooManyAttempts($limiterKey, static::LINKS_PER_PHONE_PER_HOUR)) {
            $minutes = (int) ceil(RateLimiter::availableIn($limiterKey) / 60);

            return [$payload + ['error' => 'rate_limited'], "This number already got " . static::LINKS_PER_PHONE_PER_HOUR . " setup links in the last hour. Try again in about {$minutes} minutes."];
        }
        RateLimiter::hit($limiterKey, 3600);

        try {
            $result = app(SmsService::class)->send($phone, $text, [
                'from'         => OrderObserver::FROM_PHONE_NUMBER,
                'purpose'      => 'navigator_onboarding',
                'company_uuid' => $this->companyUuid,
                'source'       => 'console',
            ]);
        } catch (\Throwable $e) {
            Log::error('[driver-onboarding] navigator link SMS failed', ['caller' => $caller, 'driver' => $driver->public_id, 'phone' => static::maskPhone($phone), 'error' => $e->getMessage()]);

            return [$payload + ['error' => 'sms_failed'], 'The text could not be sent: ' . mb_strimwidth($e->getMessage(), 0, 160, '…')];
        }

        $payload['sent']       = !(is_array($result) && ($result['success'] ?? true) === false);
        $payload['twilio_sid'] = $result['message_id'] ?? null;
        Log::info('[driver-onboarding] navigator link sent', ['caller' => $caller, 'driver' => $driver->public_id, 'phone' => static::maskPhone($phone), 'sid' => $payload['twilio_sid'], 'link' => $preview]);

        return $payload['sent']
            ? [$payload, null]
            : [$payload + ['error' => 'sms_failed'], 'The SMS provider did not accept the text.'];
    }
}
