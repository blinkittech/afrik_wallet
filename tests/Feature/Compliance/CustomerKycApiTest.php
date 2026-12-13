<?php

namespace Tests\Feature\Compliance;

use App\Models\CustomerKycProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerKycApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_save_and_submit_cameroon_kyc(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['email_verified_at' => now(), 'profile_completed_at' => now()]);
        $user->profile()->create(['phone_e164' => '+237670000111', 'country_code' => 'CM', 'city' => 'Douala', 'address_line_1' => 'Test Road']);
        $token = $this->issueToken($user);

        $this->withToken($token)->putJson('/api/auth/kyc/profile', [
            'legal_name' => 'Test Customer', 'date_of_birth' => '1990-01-01',
            'nationality' => 'CM', 'residence_country' => 'CM',
            'identity_document_type' => 'national_id', 'identity_document_number' => 'ID-12345678',
        ])->assertOk()->assertJsonPath('data.kyc.status', 'draft');

        $this->withToken($token)->post('/api/auth/kyc/documents', [
            'document_type' => 'national_id', 'document' => UploadedFile::fake()->create('id-front.jpg', 100, 'image/jpeg'),
        ])->assertCreated();
        $this->withToken($token)->post('/api/auth/kyc/documents', [
            'document_type' => 'proof_of_address', 'document' => UploadedFile::fake()->create('address.jpg', 100, 'image/jpeg'),
        ])->assertCreated();

        $this->withToken($token)->postJson('/api/auth/kyc/submit')
            ->assertOk()->assertJsonPath('data.kyc.status', 'submitted');
        $this->assertSame(CustomerKycProfile::STATUS_SUBMITTED, $user->fresh()->kycProfile->status);
        $this->withToken($token)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.kyc_status', 'submitted')->assertJsonPath('data.user.kyc_verified', false);
    }

    public function test_customer_cannot_access_another_users_kyc_profile(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $first->kycProfile()->create([
            'legal_name' => 'First Customer', 'date_of_birth' => '1990-01-01', 'nationality' => 'CM',
            'residence_country' => 'CM', 'identity_document_type' => 'national_id', 'identity_document_number' => 'FIRST-1234', 'status' => 'draft',
        ]);
        $response = $this->withToken($this->issueToken($second))->getJson('/api/auth/kyc');
        $response->assertOk()->assertJsonPath('data.kyc.status', 'not_started');
    }


    public function test_admin_must_review_documents_before_approving_customer_kyc(): void
    {
        Storage::fake('local');
        $customer = User::factory()->create(['email_verified_at' => now(), 'profile_completed_at' => now()]);
        $customer->profile()->create(['phone_e164' => '+237670000222', 'country_code' => 'CM', 'city' => 'Douala', 'address_line_1' => 'Customer Road']);
        $customerToken = $this->issueToken($customer);

        $this->withToken($customerToken)->putJson('/api/auth/kyc/profile', [
            'legal_name' => 'Review Customer', 'date_of_birth' => '1988-04-05',
            'nationality' => 'CM', 'residence_country' => 'CM',
            'identity_document_type' => 'national_id', 'identity_document_number' => 'CNI-987654',
        ])->assertOk();
        $this->withToken($customerToken)->post('/api/auth/kyc/documents', [
            'document_type' => 'national_id', 'document' => UploadedFile::fake()->create('identity.jpg', 100, 'image/jpeg'),
        ])->assertCreated();
        $this->withToken($customerToken)->post('/api/auth/kyc/documents', [
            'document_type' => 'proof_of_address', 'document' => UploadedFile::fake()->create('address.jpg', 100, 'image/jpeg'),
        ])->assertCreated();
        $this->withToken($customerToken)->postJson('/api/auth/kyc/submit')->assertOk();

        $profile = $customer->fresh()->kycProfile;
        $admin = User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(), 'is_admin' => true,
        ]);
        $admin->profile()->create(['phone_e164' => '+237670000333', 'country_code' => 'CM', 'city' => 'Douala', 'address_line_1' => 'Admin Road']);
        $adminToken = $this->issueToken($admin);

        $this->withToken($adminToken)->postJson("/api/admin/kyc/applications/{$profile->id}/start-review")
            ->assertOk()->assertJsonPath('data.status', 'under_review');

        foreach ($profile->documents()->get() as $document) {
            $this->withToken($adminToken)->postJson("/api/admin/kyc/applications/{$profile->id}/documents/{$document->id}/review", [
                'decision' => 'accepted', 'notes' => 'Document is legible and matches the submitted details.',
            ])->assertOk();
        }

        $this->withToken($adminToken)->postJson("/api/admin/kyc/applications/{$profile->id}/approve", [
            'review_notes' => 'Identity and address documents verified.',
        ])->assertOk()->assertJsonPath('data.status', 'verified');

        $this->assertTrue($customer->fresh()->kycProfile->isVerified());
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }
}
