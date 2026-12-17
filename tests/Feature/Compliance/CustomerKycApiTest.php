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
            'document_type' => 'national_id', 'document' => $this->validPngUpload('id-front.png'),
        ])->assertCreated();
        $this->withToken($token)->post('/api/auth/kyc/documents', [
            'document_type' => 'proof_of_address', 'document' => $this->validPngUpload('address.png'),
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
            'document_type' => 'national_id', 'document' => $this->validPngUpload('identity.png'),
        ])->assertCreated();
        $this->withToken($customerToken)->post('/api/auth/kyc/documents', [
            'document_type' => 'proof_of_address', 'document' => $this->validPngUpload('address.png'),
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

    public function test_admin_cannot_start_review_of_their_own_kyc_profile(): void
    {
        $admin = $this->adminUser();
        $profile = $admin->kycProfile()->create([
            'legal_name' => 'Administrator Applicant',
            'date_of_birth' => '1990-01-01',
            'nationality' => 'CM',
            'residence_country' => 'CM',
            'identity_document_type' => 'national_id',
            'identity_document_number' => 'ADMIN-CNI-001',
            'status' => CustomerKycProfile::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson("/api/admin/kyc/applications/{$profile->id}/start-review")
            ->assertForbidden();

        $this->assertSame(CustomerKycProfile::STATUS_SUBMITTED, $profile->fresh()->status);
        $this->assertDatabaseMissing('customer_kyc_reviews', [
            'kyc_profile_id' => $profile->id,
            'reviewed_by' => $admin->getKey(),
        ]);
    }

    public function test_customer_can_respond_to_additional_information_request_and_then_be_rejected(): void
    {
        Storage::fake('local');
        $customer = User::factory()->create(['email_verified_at' => now(), 'profile_completed_at' => now()]);
        $customer->profile()->create(['phone_e164' => '+237670000444', 'country_code' => 'CM', 'city' => 'Douala', 'address_line_1' => 'Review Road']);
        $customerToken = $this->issueToken($customer);

        $this->withToken($customerToken)->putJson('/api/auth/kyc/profile', [
            'legal_name' => 'Additional Information Customer', 'date_of_birth' => '1991-02-03',
            'nationality' => 'CM', 'residence_country' => 'CM',
            'identity_document_type' => 'national_id', 'identity_document_number' => 'CNI-ADD-12345',
        ])->assertOk();
        $this->withToken($customerToken)->post('/api/auth/kyc/documents', [
            'document_type' => 'national_id', 'document' => $this->validPngUpload('identity.png'),
        ])->assertCreated();
        $this->withToken($customerToken)->post('/api/auth/kyc/documents', [
            'document_type' => 'proof_of_address', 'document' => $this->validPngUpload('address.png'),
        ])->assertCreated();
        $this->withToken($customerToken)->postJson('/api/auth/kyc/submit')->assertOk();

        $profile = $customer->fresh()->kycProfile;
        $admin = $this->adminUser();
        $adminToken = $this->issueToken($admin);
        $this->withToken($adminToken)->postJson("/api/admin/kyc/applications/{$profile->id}/request-information", [
            'request' => 'Please provide a clearer proof of address document for review.',
        ])->assertOk()->assertJsonPath('data.status', 'additional_information_required');

        $this->withToken($customerToken)->postJson('/api/auth/kyc/additional-information', [
            'response' => 'I have reviewed the request and will provide the requested clarification.',
        ])->assertOk()->assertJsonPath('data.kyc.status', 'submitted');

        $this->withToken($adminToken)->postJson("/api/admin/kyc/applications/{$profile->id}/reject", [
            'reason' => 'The submitted address evidence remains insufficient for verification.',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->assertSame(CustomerKycProfile::STATUS_REJECTED, $customer->fresh()->kycProfile->status);
    }

    public function test_admin_can_suspend_reinstate_and_revoke_customer_kyc(): void
    {
        $customer = User::factory()->create();
        $customer->kycProfile()->create([
            'legal_name' => 'Verified Lifecycle Customer', 'date_of_birth' => '1990-01-01',
            'nationality' => 'CM', 'residence_country' => 'CM', 'identity_document_type' => 'national_id',
            'identity_document_number' => 'CNI-LIFECYCLE-1', 'status' => CustomerKycProfile::STATUS_VERIFIED,
            'verified_at' => now(),
        ]);
        $profile = $customer->fresh()->kycProfile;
        $adminToken = $this->issueToken($this->adminUser());

        $this->withToken($adminToken)->postJson("/api/admin/kyc/applications/{$profile->id}/suspend", [
            'reason' => 'Temporary suspension pending a compliance investigation.',
        ])->assertOk()->assertJsonPath('data.status', 'suspended');

        $this->withToken($adminToken)->postJson("/api/admin/kyc/applications/{$profile->id}/reinstate", [
            'reason' => 'The compliance investigation has been completed.',
        ])->assertOk()->assertJsonPath('data.status', 'verified');

        $this->withToken($adminToken)->postJson("/api/admin/kyc/applications/{$profile->id}/revoke", [
            'reason' => 'Verification has been revoked following new evidence.',
        ])->assertOk()->assertJsonPath('data.status', 'revoked');

        $this->withToken($adminToken)->postJson("/api/admin/kyc/applications/{$profile->id}/reinstate", [
            'reason' => 'The revocation decision has been reversed after review.',
        ])->assertOk()->assertJsonPath('data.status', 'verified');

        $this->assertTrue($customer->fresh()->kycProfile->isVerified());
    }

    public function test_customer_kyc_upload_rejects_content_that_does_not_match_an_allowed_document_type(): void
    {
        Storage::fake('local');

        $user = User::factory()->create(['email_verified_at' => now(), 'profile_completed_at' => now()]);
        $user->kycProfile()->create([
            'legal_name' => 'MIME Validation Customer',
            'date_of_birth' => '1990-01-01',
            'nationality' => 'CM',
            'residence_country' => 'CM',
            'identity_document_type' => 'national_id',
            'identity_document_number' => 'MIME-VALIDATION-001',
        ]);

        $response = $this->withToken($this->issueToken($user))->post('/api/auth/kyc/documents', [
            'document_type' => 'national_id',
            'document' => UploadedFile::fake()->createWithContent('identity.jpg', 'This is plain text, not an image.'),
        ], ['Accept' => 'application/json']);

        $response->assertUnprocessable();
        $this->assertDatabaseCount('customer_kyc_documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_customer_kyc_upload_rejects_public_storage(): void
    {
        Storage::fake('public');
        config(['customer_kyc.disk' => 'public']);

        $user = User::factory()->create(['email_verified_at' => now(), 'profile_completed_at' => now()]);
        $user->kycProfile()->create([
            'legal_name' => 'Private Storage Customer',
            'date_of_birth' => '1990-01-01',
            'nationality' => 'CM',
            'residence_country' => 'CM',
            'identity_document_type' => 'national_id',
            'identity_document_number' => 'PRIVATE-STORE-001',
        ]);

        $response = $this->withToken($this->issueToken($user))->post('/api/auth/kyc/documents', [
            'document_type' => 'national_id',
            'document' => $this->validPngUpload('identity.png'),
        ], ['Accept' => 'application/json']);

        $response->assertStatus(500)->assertJsonPath('error.code', 'private_storage_required');
        $this->assertDatabaseCount('customer_kyc_documents', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_admin_kyc_document_download_is_audited_and_sent_with_private_headers(): void
    {
        Storage::fake('local');

        $customer = User::factory()->create();
        $profile = $customer->kycProfile()->create([
            'legal_name' => 'Download Test Customer',
            'date_of_birth' => '1990-01-01',
            'nationality' => 'CM',
            'residence_country' => 'CM',
            'identity_document_type' => 'national_id',
            'identity_document_number' => 'DOWNLOAD-001',
        ]);
        $path = 'customer-kyc/'.$customer->getKey().'/'.$profile->reference.'/identity.pdf';
        Storage::disk('local')->put($path, "%PDF-1.4\nAFRIK test document\n%%EOF");
        $document = $profile->documents()->create([
            'uploaded_by' => $customer->getKey(),
            'document_type' => 'national_id',
            'original_filename' => 'identity.pdf',
            'storage_disk' => 'local',
            'storage_path' => $path,
            'mime_type' => 'application/pdf',
            'size_bytes' => Storage::disk('local')->size($path),
            'sha256' => hash('sha256', Storage::disk('local')->get($path)),
            'verification_status' => 'pending',
        ]);

        $admin = $this->adminUser();
        $response = $this->withToken($this->issueToken($admin))
            ->get("/api/admin/kyc/applications/{$profile->getKey()}/documents/{$document->getKey()}/download");

        $response->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Pragma', 'no-cache');

        $cacheDirectives = array_map(
            'trim',
            explode(',', strtolower((string) $response->headers->get('Cache-Control')))
        );
        $this->assertEqualsCanonicalizing(['private', 'no-store', 'max-age=0'], $cacheDirectives);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'customer_kyc.document_downloaded',
        ]);
    }

    private function validPngUpload(string $filename): UploadedFile
    {
        $contents = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aXcAAAAASUVORK5CYII=', true);
        $this->assertNotFalse($contents);

        return UploadedFile::fake()->createWithContent($filename, $contents);
    }

    private function adminUser(): User
    {
        $admin = User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(), 'is_admin' => true,
        ]);
        $admin->profile()->create(['phone_e164' => '+237670000555', 'country_code' => 'CM', 'city' => 'Douala', 'address_line_1' => 'Admin Road']);
        return $admin;
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }
}
