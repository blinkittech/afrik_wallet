<?php

namespace Tests\Feature\Developer;

use App\Models\DeveloperAccount;
use App\Models\DeveloperComplianceApplication;
use App\Models\DeveloperComplianceDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeveloperComplianceApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_submit_a_live_access_compliance_application(): void
    {
        $user = $this->readyUserWithDeveloperAccount();
        $response = $this->withToken($this->issueToken($user))->postJson('/api/developer/compliance/applications', $this->applicationPayload());

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', DeveloperComplianceApplication::STATUS_SUBMITTED);

        $application = DeveloperComplianceApplication::query()->whereHas('developerAccount', fn ($query) => $query->where('user_id', $user->getKey()))->firstOrFail();
        $this->assertSame('Registered company', $application->business_registration_status);
        $this->assertSame('REG-12345', $application->business_registration_number);
        $this->assertSame('Cameroon', $application->registration_country);
        $this->assertSame(['Businesses', 'Merchants'], $application->target_user_types);
        $this->assertSame(DeveloperAccount::LIVE_PENDING, $user->developerAccount->fresh()->live_access_status);
    }

    public function test_user_cannot_submit_a_second_active_compliance_application(): void
    {
        $user = $this->readyUserWithDeveloperAccount();
        $token = $this->issueToken($user);

        $this->withToken($token)->postJson('/api/developer/compliance/applications', $this->applicationPayload())->assertCreated();
        $this->withToken($token)->postJson('/api/developer/compliance/applications', $this->applicationPayload())->assertUnprocessable();

        $this->assertSame(1, DeveloperComplianceApplication::query()->count());
    }

    public function test_user_can_upload_a_private_compliance_document(): void
    {
        Storage::fake('local');
        config(['developer_compliance.disk' => 'local']);
        $user = $this->readyUserWithDeveloperAccount();
        $token = $this->issueToken($user);

        $this->withToken($token)->postJson('/api/developer/compliance/applications', $this->applicationPayload())->assertCreated();

        $response = $this->withToken($token)->post('/api/developer/compliance/documents', [
            'document_type' => 'business_registration',
            'document' => UploadedFile::fake()->createWithContent('registration.pdf', "%PDF-1.4\nAFRIK test document\n%%EOF"),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()->assertJsonPath('data.verification_status', 'pending');
        $this->assertDatabaseHas('developer_compliance_documents', [
            'document_type' => 'business_registration',
            'uploaded_by' => $user->getKey(),
            'verification_status' => 'pending',
        ]);
        $document = \App\Models\DeveloperComplianceDocument::query()->firstOrFail();
        Storage::disk('local')->assertExists($document->storage_path);
    }

    public function test_developer_compliance_upload_rejects_content_that_does_not_match_its_extension(): void
    {
        Storage::fake('local');
        config(['developer_compliance.disk' => 'local']);

        $user = $this->readyUserWithDeveloperAccount();
        $token = $this->issueToken($user);
        $this->withToken($token)->postJson('/api/developer/compliance/applications', $this->applicationPayload())->assertCreated();

        $response = $this->withToken($token)->post('/api/developer/compliance/documents', [
            'document_type' => 'business_registration',
            'document' => UploadedFile::fake()->createWithContent('registration.pdf', 'This is plain text, not a PDF.'),
        ], ['Accept' => 'application/json']);

        $response->assertUnprocessable();
        $this->assertDatabaseCount('developer_compliance_documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_developer_compliance_upload_rejects_public_storage(): void
    {
        Storage::fake('public');
        config(['developer_compliance.disk' => 'public']);

        $user = $this->readyUserWithDeveloperAccount();
        $token = $this->issueToken($user);
        $this->withToken($token)->postJson('/api/developer/compliance/applications', $this->applicationPayload())->assertCreated();

        $response = $this->withToken($token)->post('/api/developer/compliance/documents', [
            'document_type' => 'business_registration',
            'document' => UploadedFile::fake()->createWithContent('registration.pdf', "%PDF-1.4\nAFRIK test document\n%%EOF"),
        ], ['Accept' => 'application/json']);

        $response->assertStatus(500)->assertJsonPath('error.code', 'private_storage_required');
        $this->assertDatabaseCount('developer_compliance_documents', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_developer_cannot_download_another_accounts_compliance_document(): void
    {
        Storage::fake('local');

        $owner = $this->readyUserWithDeveloperAccount();
        $ownerToken = $this->issueToken($owner);
        $this->withToken($ownerToken)->postJson('/api/developer/compliance/applications', $this->applicationPayload())->assertCreated();
        $application = DeveloperComplianceApplication::query()->firstOrFail();
        $path = 'developer-compliance/'.$application->reference.'/registration.pdf';
        Storage::disk('local')->put($path, "%PDF-1.4\nAFRIK test document\n%%EOF");
        $document = DeveloperComplianceDocument::query()->create([
            'application_id' => $application->getKey(),
            'uploaded_by' => $owner->getKey(),
            'document_type' => 'business_registration',
            'original_filename' => 'registration.pdf',
            'storage_disk' => 'local',
            'storage_path' => $path,
            'mime_type' => 'application/pdf',
            'size_bytes' => Storage::disk('local')->size($path),
            'sha256' => hash('sha256', Storage::disk('local')->get($path)),
            'verification_status' => 'pending',
        ]);

        $otherUser = $this->readyUserWithDeveloperAccount();
        $otherToken = $this->issueToken($otherUser);

        $this->withToken($otherToken)
            ->get("/api/developer/compliance/documents/{$document->getKey()}/download")
            ->assertForbidden();
    }

    private function readyUserWithDeveloperAccount(): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
        DeveloperAccount::query()->create([
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);
        return $user;
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }

    private function applicationPayload(): array
    {
        return [
            'applicant_type' => 'business',
            'business_name' => 'Example Payments Ltd',
            'business_type' => 'Fintech',
            'registration_status' => 'Registered company',
            'registration_number' => 'REG-12345',
            'registration_country' => 'Cameroon',
            'operating_country' => 'Cameroon',
            'contact_phone' => '+237600000000',
            'business_description' => str_repeat('A registered technology business providing payment infrastructure. ', 2),
            'intended_use_case' => str_repeat('The business intends to integrate AFRIK Bitcoin payment services for merchants. ', 2),
            'expected_monthly_volume' => '$10,000 - $50,000',
            'operating_countries' => ['Cameroon', 'Nigeria'],
            'target_user_types' => ['Businesses', 'Merchants'],
            'requested_services' => ['Bitcoin payment integration'],
            'compliance_answers' => ['legal_operation' => 'Yes'],
            'terms_accepted' => true,
        ];
    }
}
