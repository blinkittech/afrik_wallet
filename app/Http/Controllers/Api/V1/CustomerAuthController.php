<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CustomerAccessToken;
use App\Models\CustomerAuthChallenge;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Security\TwoFactorService;
use App\Services\Activity\ActivityLogger;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\Rule;

class CustomerAuthController extends Controller
{
    public function __construct(private readonly ActivityLogger $activityLogger) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', 'unique:users,email'],
            'password' => ['required', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ]);

        $user = User::query()->create($data);
        event(new Registered($user));
        $this->activityLogger->log('auth.registered', $user, 'Customer account registered.', [], $request);

        [$token, $plain] = $this->issueToken($user, 'customer-onboarding');

        return response()->json([
            'success' => true,
            'message' => 'Account created. Verify your email, complete your profile and enable two-factor authentication before accessing wallet services.',
            'data' => [
                'user' => $this->userPayload($user),
                'onboarding_token' => $plain,
                'token_type' => 'Bearer',
                'expires_at' => $token->expires_at?->toISOString(),
                'next_steps' => ['verify_email', 'complete_profile', 'enable_two_factor'],
            ],
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            $this->activityLogger->log('auth.login.failed', $user, 'Customer login failed.', ['reason' => 'invalid_credentials'], $request);
            return response()->json(['success' => false, 'error' => ['code' => 'invalid_credentials', 'message' => 'The supplied credentials are invalid.']], 401);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $this->activityLogger->log('auth.password.accepted', $user, 'Customer password accepted.', ['two_factor_required' => $user->hasTwoFactorEnabled()], $request);

        if ($user->hasTwoFactorEnabled() && $user->two_factor_secret) {
            $plain = Str::random(64);
            DB::transaction(function () use ($user, $plain): void {
                User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                CustomerAuthChallenge::query()
                    ->where('user_id', $user->getKey())
                    ->whereNull('consumed_at')
                    ->update(['consumed_at' => now()]);
                CustomerAuthChallenge::query()->create([
                    'user_id' => $user->getKey(),
                    'token_hash' => hash('sha256', $plain),
                    'expires_at' => now()->addMinutes(5),
                ]);
            }, 3);

            return response()->json([
                'success' => true,
                'data' => ['requires_two_factor' => true, 'challenge_token' => $plain, 'expires_in' => 300],
            ], 202);
        }

        [$token, $plain] = $this->issueToken($user, 'customer-onboarding');

        return response()->json([
            'success' => true,
            'data' => [
                'requires_two_factor_setup' => true,
                'user' => $this->userPayload($user),
                'onboarding_token' => $plain,
                'token_type' => 'Bearer',
                'expires_at' => $token->expires_at?->toISOString(),
            ],
        ]);
    }

    public function verifyTwoFactorChallenge(Request $request, TwoFactorService $twoFactor): JsonResponse
    {
        $data = $request->validate([
            'challenge_token' => ['required', 'string', 'size:64'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        $result = DB::transaction(function () use ($data, $twoFactor) {
            $challenge = CustomerAuthChallenge::query()
                ->where('token_hash', hash('sha256', $data['challenge_token']))
                ->lockForUpdate()->first();

            if (! $challenge || $challenge->consumed_at || $challenge->expires_at->isPast() || $challenge->attempts >= 5) {
                return ['error' => 'challenge_expired', 'status' => 401];
            }

            $user = User::query()->whereKey($challenge->user_id)->lockForUpdate()->first();
            if (! $user || ! $user->two_factor_secret || ! $user->hasTwoFactorEnabled()) {
                return ['error' => 'two_factor_unavailable', 'status' => 403];
            }

            $step = $twoFactor->verifyCodeAndGetTimeStep($user->two_factor_secret, $data['code']);
            if ($step !== null) {
                if ($user->two_factor_last_used_at_step !== null && $step <= (int) $user->two_factor_last_used_at_step) {
                    $step = null;
                } else {
                    $user->forceFill(['two_factor_last_used_at_step' => $step])->save();
                }
            } else {
                $recovery = $user->two_factor_recovery_codes ?? [];
                $consumed = $twoFactor->consumeRecoveryCode($recovery, $data['code']);
                if ($consumed !== false) {
                    $user->forceFill(['two_factor_recovery_codes' => $consumed['remaining']])->save();
                }
            }

            if ($step === null && (! isset($consumed) || $consumed === false)) {
                $challenge->increment('attempts');
                return ['error' => 'invalid_two_factor_code', 'status' => 422];
            }

            $challenge->forceFill(['consumed_at' => now()])->save();
            return ['user' => $user];
        });

        if (isset($result['error'])) {
            return response()->json(['success' => false, 'error' => ['code' => $result['error'], 'message' => 'The authentication challenge could not be completed.']], $result['status']);
        }

        $this->activityLogger->log('auth.two_factor.login_verified', $result['user'], 'Customer completed the two-factor login challenge.', [], $request);
        [$token, $plain] = $this->issueToken($result['user'], 'customer-session');
        return response()->json(['success' => true, 'data' => [
            'user' => $this->userPayload($result['user']),
            'access_token' => $plain,
            'token_type' => 'Bearer',
            'expires_at' => $token->expires_at?->toISOString(),
        ]]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['user' => $this->userPayload($request->user())]]);
    }

    public function completeProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone_e164' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/', Rule::unique('user_profiles', 'phone_e164')->ignore($request->user()->getKey(), 'user_id')],
            'country_code' => ['required', 'string', 'size:2'],
            'city' => ['required', 'string', 'max:100'],
            'address_line_1' => ['required', 'string', 'max:190'],
            'address_line_2' => ['nullable', 'string', 'max:190'],
            'postal_code' => ['nullable', 'string', 'max:30'],
        ]);

        $profile = UserProfile::query()->updateOrCreate(['user_id' => $request->user()->getKey()], $data);
        $request->user()->forceFill(['profile_completed_at' => now()])->save();
        $this->activityLogger->log('account.profile.completed', $request->user(), 'Customer profile completed.', [], $request);

        return response()->json(['success' => true, 'message' => 'Profile completed.', 'data' => ['profile' => $profile->only(['phone_e164', 'country_code', 'city', 'address_line_1', 'address_line_2', 'postal_code'])]]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone_e164' => ['sometimes', 'required', 'string', 'regex:/^\+[1-9]\d{7,14}$/', Rule::unique('user_profiles', 'phone_e164')->ignore($request->user()->getKey(), 'user_id')],
            'country_code' => ['sometimes', 'required', 'string', 'size:2'],
            'city' => ['sometimes', 'required', 'string', 'max:100'],
            'address_line_1' => ['sometimes', 'required', 'string', 'max:190'],
            'address_line_2' => ['sometimes', 'nullable', 'string', 'max:190'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:30'],
        ]);
        $profile = UserProfile::query()->updateOrCreate(['user_id' => $request->user()->getKey()], $data);
        if ($profile->phone_e164 && $profile->country_code && $profile->city && $profile->address_line_1) {
            $request->user()->forceFill(['profile_completed_at' => $request->user()->profile_completed_at ?? now()])->save();
        }
        $this->activityLogger->log('account.profile.updated', $request->user(), 'Customer profile updated.', [], $request);
        return response()->json(['success' => true, 'data' => ['profile' => $profile->only(['phone_e164', 'country_code', 'city', 'address_line_1', 'address_line_2', 'postal_code'])]]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ]);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['success' => false, 'error' => ['code' => 'current_password_invalid']], 422);
        }
        DB::transaction(function () use ($user, $data): void {
            $user->forceFill(['password' => $data['password'], 'password_changed_at' => now()])->save();
            CustomerAccessToken::query()->where('user_id', $user->getKey())->delete();
        });
        $this->activityLogger->log('security.password.changed', $user, 'Customer changed account password.', [], $request);
        [$token, $plain] = $this->issueToken($user->fresh(), 'customer-session');
        return response()->json(['success' => true, 'message' => 'Password changed. Other sessions have been signed out.', 'data' => ['access_token' => $plain, 'token_type' => 'Bearer', 'expires_at' => $token->expires_at?->toISOString()]]);
    }

    public function regenerateRecoveryCodes(Request $request, TwoFactorService $twoFactor): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $user = $request->user();
        $codes = DB::transaction(function () use ($user, $data, $twoFactor) {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->two_factor_secret || ! $locked->hasTwoFactorEnabled()) return null;
            $step = $twoFactor->verifyCodeAndGetTimeStep($locked->two_factor_secret, $data['code']);
            if ($step === null || ($locked->two_factor_last_used_at_step !== null && $step <= (int) $locked->two_factor_last_used_at_step)) return false;
            $newCodes = $twoFactor->generateRecoveryCodes();
            $locked->forceFill(['two_factor_recovery_codes' => $newCodes['hashed'], 'two_factor_last_used_at_step' => $step])->save();
            return $newCodes['plain'];
        });
        if ($codes === null) return response()->json(['success' => false, 'error' => ['code' => 'two_factor_not_enabled']], 409);
        if ($codes === false) return response()->json(['success' => false, 'error' => ['code' => 'invalid_or_replayed_code']], 422);
        $this->activityLogger->log('security.recovery_codes.regenerated', $user, 'Customer regenerated recovery codes.', ['remaining' => count($codes)], $request);
        return response()->json(['success' => true, 'message' => 'New recovery codes generated. Previous codes are no longer valid.', 'data' => ['recovery_codes' => $codes]]);
    }

    public function disableTwoFactor(Request $request, TwoFactorService $twoFactor): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string'], 'code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $user = $request->user();
        if (! Hash::check($data['password'], $user->password)) return response()->json(['success' => false, 'error' => ['code' => 'invalid_credentials']], 422);
        $disabled = DB::transaction(function () use ($user, $data, $twoFactor) {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->two_factor_secret || ! $locked->hasTwoFactorEnabled()) return false;
            $step = $twoFactor->verifyCodeAndGetTimeStep($locked->two_factor_secret, $data['code']);
            if ($step === null || ($locked->two_factor_last_used_at_step !== null && $step <= (int) $locked->two_factor_last_used_at_step)) return null;
            $locked->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_enabled_at' => null, 'two_factor_last_used_at_step' => null])->save();
            CustomerAccessToken::query()->where('user_id', $locked->getKey())->delete();
            return true;
        });
        if ($disabled === false) return response()->json(['success' => false, 'error' => ['code' => 'two_factor_not_enabled']], 409);
        if ($disabled === null) return response()->json(['success' => false, 'error' => ['code' => 'invalid_or_replayed_code']], 422);
        $this->activityLogger->log('security.two_factor.disabled', $user, 'Customer disabled Google Authenticator.', [], $request);
        return response()->json(['success' => true, 'message' => 'Two-factor authentication disabled. Sign in again to continue.']);
    }

    public function setupTwoFactor(Request $request, TwoFactorService $twoFactor): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasVerifiedEmail() || ! $user->hasCompletedProfile()) {
            return response()->json(['success' => false, 'error' => ['code' => 'account_setup_incomplete', 'message' => 'Verify your email and complete your profile first.']], 403);
        }
        if ($user->hasTwoFactorEnabled()) {
            return response()->json(['success' => false, 'error' => ['code' => 'two_factor_already_enabled']], 409);
        }

        $secret = $twoFactor->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_enabled_at' => null])->save();
        $this->activityLogger->log('security.two_factor.setup_started', $user, 'Customer started Google Authenticator setup.', [], $request);

        return response()->json(['success' => true, 'data' => [
            'secret' => $secret,
            'qr_code_data_uri' => $twoFactor->getQrCodeDataUri($user->email, $secret),
            'issuer' => config('app.name', 'AFRIK'),
            'account' => $user->email,
        ]]);
    }

    public function confirmTwoFactor(Request $request, TwoFactorService $twoFactor): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $user = $request->user();

        $result = DB::transaction(function () use ($user, $data, $twoFactor) {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->two_factor_secret || $locked->hasTwoFactorEnabled()) {
                return null;
            }
            $step = $twoFactor->verifyCodeAndGetTimeStep($locked->two_factor_secret, $data['code']);
            if ($step === null || ($locked->two_factor_last_used_at_step !== null && $step <= (int) $locked->two_factor_last_used_at_step)) {
                return false;
            }
            $codes = $twoFactor->generateRecoveryCodes();
            $locked->forceFill([
                'two_factor_enabled_at' => now(),
                'two_factor_recovery_codes' => $codes['hashed'],
                'two_factor_last_used_at_step' => $step,
            ])->save();
            return $codes['plain'];
        });

        if ($result === null) return response()->json(['success' => false, 'error' => ['code' => 'two_factor_setup_not_started_or_already_enabled']], 409);
        if ($result === false) return response()->json(['success' => false, 'error' => ['code' => 'invalid_or_replayed_code']], 422);

        $this->activityLogger->log('security.two_factor.enabled', $request->user(), 'Customer enabled Google Authenticator.', [], $request);
        return response()->json(['success' => true, 'message' => 'Two-factor authentication enabled. Store these recovery codes securely. They will not be shown again.', 'data' => ['recovery_codes' => $result]]);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasVerifiedEmail()) $user->sendEmailVerificationNotification();
        return response()->json(['success' => true, 'message' => 'If verification is still required, a new email has been sent.']);
    }

    public function verifyEmail(Request $request, string $id, string $hash): JsonResponse
    {
        $user = User::query()->find($id);
        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return response()->json(['success' => false, 'error' => ['code' => 'invalid_verification_link']], 403);
        }
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }
        $this->activityLogger->log('auth.email.verified', $user, 'Customer email address verified.', [], $request);
        return response()->json(['success' => true, 'message' => 'Email address verified.']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);
        Password::sendResetLink(['email' => $request->string('email')->toString()]);
        return response()->json(['success' => true, 'message' => 'If an account exists for that email, password reset instructions have been sent.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ]);

        $status = Password::reset($data, function (User $user, string $password) use ($request): void {
            $user->forceFill(['password' => $password, 'password_changed_at' => now(), 'remember_token' => Str::random(60)])->save();
            CustomerAccessToken::query()->where('user_id', $user->getKey())->delete();
            $this->activityLogger->log('security.password.reset', $user, 'Customer reset account password.', [], $request);
        });

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json(['success' => false, 'error' => ['code' => 'password_reset_failed', 'message' => __($status)]], 422);
        }
        return response()->json(['success' => true, 'message' => 'Password reset successfully. Please sign in again.']);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->activityLogger->log('auth.logout', $request->user(), 'Customer signed out.', [], $request);
        $request->attributes->get('customer_access_token')?->delete();
        return response()->json(['success' => true, 'message' => 'Signed out.']);
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['remaining' => count($request->user()->two_factor_recovery_codes ?? [])]]);
    }

    private function issueToken(User $user, string $name): array
    {
        $secret = Str::random(64);
        $token = CustomerAccessToken::query()->create([
            'user_id' => $user->getKey(),
            'name' => $name,
            'token_hash' => hash('sha256', $secret),
            'abilities' => ['customer'],
            'expires_at' => now()->addDays(30),
        ]);
        return [$token, $token->getKey().'|'.$secret];
    }

    private function userPayload(User $user): array
    {
        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => $user->hasVerifiedEmail(),
            'profile_completed' => $user->hasCompletedProfile(),
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
            'created_at' => $user->created_at?->toISOString(),
        ];
    }
}
