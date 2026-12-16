<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Activity\ActivityLogger;
use App\Services\Security\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;

class UserAuthController extends Controller
{
    public function register(Request $request, ActivityLogger $activityLogger): JsonResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email'))), 'phone' => trim((string) $request->input('phone'))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'regex:/^\+[1-9][0-9]{6,14}$/', 'unique:user_profiles,phone_e164'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);

        $user = DB::transaction(function () use ($data) {
            $user = User::query()->create([
                'name' => $data['name'] ?? Str::before($data['email'], '@'),
                'email' => Str::lower(trim($data['email'])),
                'password' => $data['password'],
            ]);
            UserProfile::query()->create([
                'user_id' => $user->getKey(),
                'phone_e164' => trim($data['phone']),
            ]);
            return $user;
        });

        $activityLogger->log('authentication.registered', $user, 'A user account was registered through the API.');
        try { $user->sendEmailVerificationNotification(); } catch (\Throwable $e) { report($e); }
        $token = $this->issueToken($user);

        return response()->json([
            'success' => true,
            'message' => 'Account created. Verify your email, complete your profile, and enable two-factor authentication.',
            'data' => ['user' => $this->userData($user), 'access_token' => $token, 'token_type' => 'Bearer', 'expires_at' => $user->fresh()->api_token_expires_at?->toISOString()],
        ], 201);
    }

    public function login(Request $request, ActivityLogger $activityLogger): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $email = Str::lower(trim($data['email']));
        $key = 'user-api-login:'.$email.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['success' => false, 'error' => ['code' => 'too_many_attempts', 'message' => 'Too many login attempts. Try again later.']], 429);
        }
        $user = User::query()->where('email', $email)->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($key, 60);
            $activityLogger->log('authentication.login_failed', $user, 'An API login attempt failed.', ['email' => $email]);
            return response()->json(['success' => false, 'error' => ['code' => 'invalid_credentials', 'message' => 'The email address or password is incorrect.']], 422);
        }
        RateLimiter::clear($key);
        if (! $user->hasVerifiedEmail()) {
            try { $user->sendEmailVerificationNotification(); } catch (\Throwable $e) { report($e); }
            return response()->json(['success' => false, 'error' => ['code' => 'email_verification_required', 'message' => 'Verify your email address. A new verification link has been requested.']], 403);
        }

        $activityLogger->log('authentication.password_verified', $user, 'API password authentication succeeded.');
        if ($user->hasTwoFactorEnabled()) {
            $challenge = Str::random(64);
            $user->forceFill([
                'api_auth_challenge_hash' => hash('sha256', $challenge),
                'api_auth_challenge_expires_at' => now()->addMinutes(5),
                'api_auth_challenge_attempts' => 0,
            ])->save();
            return response()->json(['success' => true, 'data' => ['requires_two_factor' => true, 'challenge_token' => $challenge, 'expires_in' => 300]], 202);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $token = $this->issueToken($user);
        return response()->json(['success' => true, 'data' => ['requires_two_factor_setup' => true, 'access_token' => $token, 'token_type' => 'Bearer', 'expires_at' => $user->fresh()->api_token_expires_at?->toISOString(), 'user' => $this->userData($user)] ]);
    }

    public function verifyEmail(string $uuid, string $hash, ActivityLogger $activityLogger): JsonResponse
    {
        $user = User::query()->findOrFail($uuid);
        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return response()->json(['success' => false, 'error' => ['code' => 'invalid_verification_link', 'message' => 'The verification link is invalid.']], 403);
        }
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            $activityLogger->log('authentication.email_verified', $user, 'Email address verification succeeded.');
        }
        return response()->json(['success' => true, 'message' => 'Email address verified.']);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return response()->json([
            'success' => true,
            'message' => 'If the account requires verification, a new link has been sent.',
        ]);
    }

    public function completeProfile(Request $request, ActivityLogger $activityLogger): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => ['sometimes', 'required', 'string', 'regex:/^\+[1-9][0-9]{6,14}$/', Rule::unique('user_profiles', 'phone_e164')->ignore($user->profile?->getKey())],
            'country_code' => ['required', 'string', 'size:2'],
            'city' => ['required', 'string', 'max:100'],
            'address_line_1' => ['required', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:30'],
        ]);

        $profileData = [
            'country_code' => strtoupper($data['country_code']),
            'city' => $data['city'],
            'address_line_1' => $data['address_line_1'],
            'address_line_2' => $data['address_line_2'] ?? null,
            'postal_code' => $data['postal_code'] ?? null,
        ];
        if (array_key_exists('phone', $data)) {
            $profileData['phone_e164'] = $data['phone'];
        }

        $user->loadMissing('profile');
        $before = [
            'name' => $user->name,
            'phone' => $user->profile?->phone_e164,
            'country_code' => $user->profile?->country_code,
            'city' => $user->profile?->city,
            'address_line_1' => $user->profile?->address_line_1,
            'address_line_2' => $user->profile?->address_line_2,
            'postal_code' => $user->profile?->postal_code,
        ];
        $user = DB::transaction(function () use ($user, $profileData, $data, $activityLogger, $request, $before): User {
            $user->profile()->updateOrCreate(['user_id' => $user->getKey()], $profileData);
            $userUpdates = ['profile_completed_at' => now()];
            if (array_key_exists('name', $data)) {
                $userUpdates['name'] = $data['name'];
            }
            $user->forceFill($userUpdates)->save();
            $fresh = $user->fresh('profile');
            $after = [
                'name' => $fresh->name,
                'phone' => $fresh->profile?->phone_e164,
                'country_code' => $fresh->profile?->country_code,
                'city' => $fresh->profile?->city,
                'address_line_1' => $fresh->profile?->address_line_1,
                'address_line_2' => $fresh->profile?->address_line_2,
                'postal_code' => $fresh->profile?->postal_code,
            ];
            $activityLogger->log('profile.completed', $fresh, 'The user profile was completed or updated through the API.', [
                'before' => $before,
                'after' => $after,
            ], $request);
            return $fresh;
        }, 3);

        return response()->json(['success' => true, 'message' => 'Profile saved.', 'data' => ['user' => $this->userData($user)]]);
    }

    public function setupTwoFactor(Request $request, TwoFactorService $twoFactor, ActivityLogger $activityLogger): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasVerifiedEmail()) return response()->json(['success' => false, 'error' => ['code' => 'email_verification_required', 'message' => 'Verify your email first.']], 403);
        if (! $user->hasCompletedProfile()) return response()->json(['success' => false, 'error' => ['code' => 'profile_completion_required', 'message' => 'Complete your profile first.']], 403);
        if ($user->hasTwoFactorEnabled()) return response()->json(['success' => false, 'error' => ['code' => 'two_factor_already_enabled', 'message' => 'Two-factor authentication is already enabled.']], 409);
        $secret = $user->two_factor_setup_secret ?: $twoFactor->generateSecret();
        $user->forceFill(['two_factor_setup_secret' => $secret])->save();
        $activityLogger->log('security.two_factor_setup_started', $user, 'Authenticator enrollment was started.', ['before' => ['enabled' => false, 'setup_pending' => false], 'after' => ['enabled' => false, 'setup_pending' => true]], $request);
        return response()->json(['success' => true, 'data' => ['secret' => $secret, 'qr_code_data_uri' => $twoFactor->getQrCodeDataUri($user->email, $secret)]]);
    }

    public function confirmTwoFactor(Request $request, TwoFactorService $twoFactor, ActivityLogger $activityLogger): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        $user = $request->user();
        $codes = $twoFactor->generateRecoveryCodes();

        $result = DB::transaction(function () use ($user, $data, $twoFactor, $codes, $activityLogger, $request): array {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->two_factor_setup_secret) {
                return ['status' => 'setup_not_started'];
            }
            if ($locked->hasTwoFactorEnabled()) {
                return ['status' => 'already_enabled'];
            }
            $step = $twoFactor->verifyCodeAndGetTimeStep($locked->two_factor_setup_secret, $data['code']);
            if ($step === null || ($locked->two_factor_last_used_at_step !== null && $step <= (int) $locked->two_factor_last_used_at_step)) {
                return ['status' => 'invalid'];
            }
            $locked->forceFill([
                'two_factor_secret' => $locked->two_factor_setup_secret,
                'two_factor_setup_secret' => null,
                'two_factor_recovery_codes' => $codes['hashed'],
                'two_factor_enabled_at' => now(),
                'two_factor_last_used_at_step' => $step,
            ])->save();
            $activityLogger->log('security.two_factor_enabled', $locked, 'Authenticator-based two-factor authentication was enabled.', ['before' => ['enabled' => false], 'after' => ['enabled' => true, 'enabled_at' => $locked->two_factor_enabled_at?->toIso8601String()]], $request);
            return ['status' => 'success'];
        }, 3);

        if ($result['status'] === 'setup_not_started') {
            return response()->json(['success' => false, 'error' => ['code' => 'setup_not_started', 'message' => 'Start two-factor setup first.']], 409);
        }
        if ($result['status'] === 'already_enabled') {
            return response()->json(['success' => false, 'error' => ['code' => 'two_factor_already_enabled', 'message' => 'Two-factor authentication is already enabled.']], 409);
        }
        if ($result['status'] !== 'success') {
            $activityLogger->log('security.two_factor_setup_failed', $user, 'An invalid or previously used authenticator code was submitted during enrollment.');
            return response()->json(['success' => false, 'error' => ['code' => 'invalid_totp', 'message' => 'The authenticator code is invalid or has already been used.']], 422);
        }

        return response()->json(['success' => true, 'message' => 'Two-factor authentication enabled. Store your recovery codes securely. They are shown only once.', 'data' => ['recovery_codes' => $codes['plain']]]);
    }

    public function regenerateRecoveryCodes(Request $request, TwoFactorService $twoFactor, ActivityLogger $activityLogger): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'digits:6'],
            'current_password' => ['required', 'string'],
        ]);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['success' => false, 'error' => ['code' => 'current_password_incorrect', 'message' => 'The current password is incorrect.']], 422);
        }

        $codes = $twoFactor->generateRecoveryCodes();
        $result = DB::transaction(function () use ($user, $data, $twoFactor, $codes, $activityLogger, $request): string {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->hasTwoFactorEnabled() || ! is_string($locked->two_factor_secret) || $locked->two_factor_secret === '') {
                return 'two_factor_not_enabled';
            }
            $step = $twoFactor->verifyCodeAndGetTimeStep($locked->two_factor_secret, $data['code']);
            if ($step === null || ($locked->two_factor_last_used_at_step !== null && $step <= (int) $locked->two_factor_last_used_at_step)) {
                return 'invalid_code';
            }
            $locked->forceFill([
                'two_factor_recovery_codes' => $codes['hashed'],
                'two_factor_last_used_at_step' => $step,
            ])->save();
            $activityLogger->log('security.recovery_codes_regenerated', $locked, 'The user regenerated their authenticator recovery codes.', [], $request);
            return 'success';
        }, 3);

        if ($result === 'two_factor_not_enabled') {
            return response()->json(['success' => false, 'error' => ['code' => 'two_factor_not_enabled', 'message' => 'Two-factor authentication is not enabled.']], 409);
        }
        if ($result !== 'success') {
            $activityLogger->log('security.recovery_codes_regeneration_failed', $user, 'Recovery code regeneration was rejected because the authenticator code was invalid or already used.');
            return response()->json(['success' => false, 'error' => ['code' => 'invalid_totp', 'message' => 'The authenticator code is invalid or has already been used.']], 422);
        }

        return response()->json(['success' => true, 'message' => 'Recovery codes regenerated. Previous recovery codes are no longer valid.', 'data' => ['recovery_codes' => $codes['plain']]]);
    }

    public function disableTwoFactor(Request $request, TwoFactorService $twoFactor, ActivityLogger $activityLogger): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'digits:6'],
            'current_password' => ['required', 'string'],
        ]);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['success' => false, 'error' => ['code' => 'current_password_incorrect', 'message' => 'The current password is incorrect.']], 422);
        }

        $result = DB::transaction(function () use ($user, $data, $twoFactor): string {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->hasTwoFactorEnabled() || ! is_string($locked->two_factor_secret) || $locked->two_factor_secret === '') {
                return 'two_factor_not_enabled';
            }
            $step = $twoFactor->verifyCodeAndGetTimeStep($locked->two_factor_secret, $data['code']);
            if ($step === null || ($locked->two_factor_last_used_at_step !== null && $step <= (int) $locked->two_factor_last_used_at_step)) {
                return 'invalid_code';
            }
            $locked->forceFill([
                'two_factor_secret' => null,
                'two_factor_setup_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_enabled_at' => null,
                'two_factor_last_used_at_step' => null,
                'api_token_hash' => null,
                'api_token_expires_at' => null,
                'api_token_last_used_at' => null,
                'api_auth_challenge_hash' => null,
                'api_auth_challenge_expires_at' => null,
                'api_auth_challenge_attempts' => 0,
            ])->save();
            return 'success';
        });

        if ($result === 'two_factor_not_enabled') {
            return response()->json(['success' => false, 'error' => ['code' => 'two_factor_not_enabled', 'message' => 'Two-factor authentication is not enabled.']], 409);
        }
        if ($result !== 'success') {
            $activityLogger->log('security.two_factor_disable_failed', $user, 'Two-factor authentication disable was rejected because the authenticator code was invalid or already used.');
            return response()->json(['success' => false, 'error' => ['code' => 'invalid_totp', 'message' => 'The authenticator code is invalid or has already been used.']], 422);
        }

        $activityLogger->log('security.two_factor_disabled', $user, 'Two-factor authentication was disabled. The active API token was revoked.', ['before' => ['enabled' => true], 'after' => ['enabled' => false, 'active_api_token' => false]], $request);
        return response()->json(['success' => true, 'message' => 'Two-factor authentication disabled. Sign in again to receive an onboarding token.']);
    }

    public function completeTwoFactorChallenge(Request $request, TwoFactorService $twoFactor, ActivityLogger $activityLogger): JsonResponse
    {
        $data = $request->validate([
            'challenge_token' => ['required', 'string'],
            'code' => ['required', 'string', 'max:64'],
        ]);
        $hash = hash('sha256', $data['challenge_token']);

        $result = DB::transaction(function () use ($hash, $data, $twoFactor): array {
            $user = User::query()->where('api_auth_challenge_hash', $hash)->lockForUpdate()->first();
            if (! $user || ! $user->api_auth_challenge_expires_at || $user->api_auth_challenge_expires_at->isPast()) {
                return ['status' => 'expired'];
            }
            if ((int) $user->api_auth_challenge_attempts >= 5) {
                $user->forceFill(['api_auth_challenge_hash' => null, 'api_auth_challenge_expires_at' => null])->save();
                return ['status' => 'locked', 'user' => $user];
            }
            if (! $user->hasTwoFactorEnabled() || ! is_string($user->two_factor_secret) || $user->two_factor_secret === '') {
                $user->forceFill(['api_auth_challenge_hash' => null, 'api_auth_challenge_expires_at' => null])->save();
                return ['status' => 'unavailable'];
            }

            $step = null;
            $recoveryCodes = $user->two_factor_recovery_codes ?? [];
            if (preg_match('/^\\d{6}$/', $data['code'])) {
                $step = $twoFactor->verifyCodeAndGetTimeStep($user->two_factor_secret, $data['code']);
                $valid = $step !== null && ($user->two_factor_last_used_at_step === null || $step > (int) $user->two_factor_last_used_at_step);
            } else {
                $consumed = $twoFactor->consumeRecoveryCode($recoveryCodes, $data['code']);
                $valid = $consumed !== false;
                if ($valid) {
                    $recoveryCodes = $consumed['remaining'];
                }
            }

            if (! $valid) {
                $user->api_auth_challenge_attempts = (int) $user->api_auth_challenge_attempts + 1;
                if ($user->api_auth_challenge_attempts >= 5) {
                    $user->api_auth_challenge_hash = null;
                    $user->api_auth_challenge_expires_at = null;
                    $user->save();
                    return ['status' => 'locked', 'user' => $user];
                }
                $user->save();
                return ['status' => 'invalid', 'user' => $user];
            }

            if ($step !== null) {
                $user->two_factor_last_used_at_step = $step;
            }
            $user->two_factor_recovery_codes = $recoveryCodes;
            $user->api_auth_challenge_hash = null;
            $user->api_auth_challenge_expires_at = null;
            $user->api_auth_challenge_attempts = 0;
            $user->save();

            return ['status' => 'success', 'user' => $user];
        });

        if ($result['status'] === 'expired') {
            return response()->json(['success' => false, 'error' => ['code' => 'challenge_expired', 'message' => 'The authentication challenge is invalid or expired.']], 401);
        }
        if ($result['status'] === 'unavailable') {
            return response()->json(['success' => false, 'error' => ['code' => 'two_factor_unavailable', 'message' => 'Two-factor authentication is not correctly configured for this account. Contact support.']], 409);
        }
        if ($result['status'] === 'locked') {
            if (isset($result['user'])) {
                $activityLogger->log('authentication.two_factor_locked', $result['user'], 'The authenticator challenge was locked after repeated failed attempts.');
            }
            return response()->json(['success' => false, 'error' => ['code' => 'challenge_locked', 'message' => 'Too many invalid authenticator attempts. Sign in again.']], 429);
        }
        if ($result['status'] === 'invalid') {
            $activityLogger->log('authentication.two_factor_failed', $result['user'], 'An invalid authenticator challenge was submitted.');
            return response()->json(['success' => false, 'error' => ['code' => 'invalid_two_factor_code', 'message' => 'The authenticator or recovery code is invalid.']], 422);
        }

        $user = $result['user'];
        $user->forceFill(['last_login_at' => now()])->save();
        $activityLogger->log('authentication.two_factor_succeeded', $user, 'API two-factor authentication succeeded.');
        $token = $this->issueToken($user);
        return response()->json(['success' => true, 'data' => ['access_token' => $token, 'token_type' => 'Bearer', 'expires_at' => $user->fresh()->api_token_expires_at?->toISOString(), 'user' => $this->userData($user)]]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);
        $status = Password::sendResetLink(['email' => Str::lower(trim($data['email']))]);
        return response()->json([
            'success' => true,
            'message' => 'If an account exists for that email, password reset instructions have been sent.',
        ]);
    }

    public function resetPassword(Request $request, ActivityLogger $activityLogger): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);
        $status = Password::reset(
            ['email' => Str::lower(trim($data['email'])), 'token' => $data['token'], 'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation')],
            function (User $user, string $password) use ($activityLogger): void {
                $user->forceFill([
                    'password' => $password,
                    'password_changed_at' => now(),
                    'api_token_hash' => null,
                    'api_token_expires_at' => null,
                    'api_token_last_used_at' => null,
                    'api_auth_challenge_hash' => null,
                    'api_auth_challenge_expires_at' => null,
                    'api_auth_challenge_attempts' => 0,
                ])->save();
                $activityLogger->log('security.password_reset', $user, 'The account password was reset.');
            }
        );
        if ($status !== Password::PASSWORD_RESET) {
            return response()->json(['success' => false, 'error' => ['code' => 'password_reset_failed', 'message' => __($status)]], 422);
        }
        return response()->json(['success' => true, 'message' => 'Password reset successfully. Sign in using your new password.']);
    }

    public function changePassword(Request $request, ActivityLogger $activityLogger): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['success' => false, 'error' => ['code' => 'current_password_incorrect', 'message' => 'The current password is incorrect.']], 422);
        }
        $user->forceFill([
            'password' => $data['password'],
            'password_changed_at' => now(),
            'api_token_hash' => null,
            'api_token_expires_at' => null,
            'api_token_last_used_at' => null,
            'api_auth_challenge_hash' => null,
            'api_auth_challenge_expires_at' => null,
            'api_auth_challenge_attempts' => 0,
        ])->save();
        $activityLogger->log('security.password_changed', $user, 'The account password was changed.', ['before' => ['password_set' => true], 'after' => ['password_set' => true, 'password_changed_at' => $user->password_changed_at?->toIso8601String(), 'active_api_token' => false]], $request);
        return response()->json(['success' => true, 'message' => 'Password changed. Sign in again using your new password.']);
    }

    public function logout(Request $request, ActivityLogger $activityLogger): JsonResponse
    {
        $user = $request->user();
        $activityLogger->log('authentication.logout', $user, 'User signed out from the API.');
        $user->forceFill(['api_token_hash' => null, 'api_token_expires_at' => null, 'api_token_last_used_at' => null])->save();
        return response()->json(['success' => true, 'message' => 'Signed out successfully.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['user' => $this->userData($request->user()->loadMissing(['profile', 'kycProfile']))]]);
    }

    private function issueToken(User $user): string
    {
        $plain = Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $plain),
            'api_token_expires_at' => now()->addDays(30),
            'api_token_last_used_at' => now(),
            'api_auth_challenge_hash' => null,
            'api_auth_challenge_expires_at' => null,
            'api_auth_challenge_attempts' => 0,
        ])->save();
        return $plain;
    }

    private function userData(User $user): array
    {
        return [
            'uuid' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => $user->hasVerifiedEmail(),
            'phone' => $user->profile?->phone_e164,
            'profile' => $user->profile ? [
                'country_code' => $user->profile->country_code,
                'city' => $user->profile->city,
                'address_line_1' => $user->profile->address_line_1,
                'address_line_2' => $user->profile->address_line_2,
                'postal_code' => $user->profile->postal_code,
            ] : null,
            'profile_completed' => $user->hasCompletedProfile(),
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
            'security' => [
                'two_factor_enabled' => $user->hasTwoFactorEnabled(),
                'two_factor_enabled_at' => $user->two_factor_enabled_at?->toIso8601String(),
                'recovery_codes_remaining' => is_array($user->two_factor_recovery_codes) ? count($user->two_factor_recovery_codes) : 0,
                'password_changed_at' => $user->password_changed_at?->toIso8601String(),
            ],
            'kyc_status' => $user->kycProfile?->status ?? 'not_started',
            'kyc_verified' => $user->kycProfile?->isVerified() ?? false,
        ];
    }
}
