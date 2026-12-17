<?php

namespace Tests\Feature\Admin;

use App\Models\DeveloperAccount;
use App\Models\DeveloperComplianceApplication;
use App\Models\DeveloperComplianceDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeveloperComplianceReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_cannot_access_compliance_review_queue(): void
    {
        $user = $this->createReadyUser(['is_admin' => false]);

        $this->withToken($this->issueToken($user))
            ->getJson('/api/admin/developer/compliance/applications')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'admin_access_required');
    }

    public function test_admin_cannot_review_their_own_developer_compliance_application(): void
    {
        $admin = $this->createReadyUser(['is_admin' => true]);
        ['account' => $account, 'application' => $application] = $this->createComplianceApplication([], $admin);

        $this->withToken($this->issueToken($admin))
            ->postJson("/api/admin/developer/compliance/applications/{$application->id}/start-review")
            ->assertForbidden();

        $this->assertSame(DeveloperComplianceApplication::STATUS_SUBMITTED, $application->fresh()->status);
        $this->assertSame(DeveloperAccount::LIVE_PENDING, $account->fresh()->live_access_status);
        $this->assertNull($application->fresh()->reviewed_by);
    }

    public function test_admin_can_move_submitted_application_into_review(): void
    {
        $admin = $this->createReadyUser(['is_admin' => true]);
        ['account' => $account, 'application' => $application] = $this->createComplianceApplication();

        $this->withToken($this->issueToken($admin))
            ->postJson("/api/admin/developer/compliance/applications/{$application->id}/start-review")
            ->assertOk()
            ->assertJsonPath('data.status', DeveloperComplianceApplication::STATUS_UNDER_REVIEW);

        $this->assertSame(DeveloperComplianceApplication::STATUS_UNDER_REVIEW, $application->fresh()->status);
        $this->assertSame(DeveloperAccount::LIVE_UNDER_REVIEW, $account->fresh()->live_access_status);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'developer.compliance.application_review_started',
        ]);
        $audit = \App\Models\ActivityLog::query()->where('event', 'developer.compliance.application_review_started')->latest('id')->firstOrFail();
        $this->assertSame(DeveloperComplianceApplication::STATUS_SUBMITTED, $audit->metadata['before']['application_status']);
        $this->assertSame(DeveloperComplianceApplication::STATUS_UNDER_REVIEW, $audit->metadata['after']['application_status']);
        $this->assertSame(DeveloperAccount::LIVE_PENDING, $audit->metadata['before']['live_access_status']);
        $this->assertSame(DeveloperAccount::LIVE_UNDER_REVIEW, $audit->metadata['after']['live_access_status']);
    }

    public function test_admin_can_accept_a_compliance_document_and_audit_the_decision(): void
    {
        $admin = $this->createReadyUser(['is_admin' => true]);
        ['application' => $application] = $this->createComplianceApplication(['status' => DeveloperComplianceApplication::STATUS_UNDER_REVIEW]);
        $document = $this->createDocument($application);

        $this->withToken($this->issueToken($admin))
            ->postJson("/api/admin/developer/compliance/applications/{$application->id}/documents/{$document->id}/review", [
                'verification_status' => DeveloperComplianceDocument::STATUS_ACCEPTED,
                'review_notes' => 'Document is legible and details match the application.',
            ])
            ->assertOk();

        $this->assertSame(DeveloperComplianceDocument::STATUS_ACCEPTED, $document->fresh()->verification_status);
        $this->assertSame($admin->getKey(), $document->fresh()->reviewed_by);
        $this->assertNotNull($document->fresh()->reviewed_at);
        $this->assertDatabaseHas('activity_logs', ['user_id' => $admin->getKey(), 'event' => 'developer.compliance.document_reviewed']);
    }

    public function test_admin_cannot_approve_while_latest_uploaded_documents_are_pending(): void
    {
        $admin = $this->createReadyUser(['is_admin' => true]);
        ['account' => $account, 'application' => $application] = $this->createComplianceApplication(['status' => DeveloperComplianceApplication::STATUS_UNDER_REVIEW]);
        $this->createDocument($application);

        $this->withToken($this->issueToken($admin))
            ->postJson("/api/admin/developer/compliance/applications/{$application->id}/approve")
            ->assertStatus(409);

        $this->assertSame(DeveloperComplianceApplication::STATUS_UNDER_REVIEW, $application->fresh()->status);
        $this->assertSame(DeveloperAccount::LIVE_UNDER_REVIEW, $account->fresh()->live_access_status);
    }

    public function test_accepted_replacement_document_supersedes_an_older_rejected_upload(): void
    {
        $admin = $this->createReadyUser(['is_admin' => true]);
        ['application' => $application] = $this->createComplianceApplication(['status' => DeveloperComplianceApplication::STATUS_UNDER_REVIEW]);

        $this->createDocument($application, [
            'verification_status' => DeveloperComplianceDocument::STATUS_REJECTED,
            'reviewed_by' => $admin->getKey(),
            'reviewed_at' => now(),
            'review_notes' => 'The image is not legible.',
        ]);
        $replacement = $this->createDocument($application, [
            'verification_status' => DeveloperComplianceDocument::STATUS_ACCEPTED,
            'reviewed_by' => $admin->getKey(),
            'reviewed_at' => now(),
            'original_filename' => 'registration-replacement.pdf',
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson("/api/admin/developer/compliance/applications/{$application->id}/approve")
            ->assertOk();

        $this->assertSame(DeveloperComplianceApplication::STATUS_APPROVED, $application->fresh()->status);
        $this->assertSame(DeveloperComplianceDocument::STATUS_ACCEPTED, $replacement->fresh()->verification_status);
    }

    public function test_admin_approval_updates_application_and_live_access_and_is_audited(): void
    {
        $admin = $this->createReadyUser(['is_admin' => true]);
        ['account' => $account, 'application' => $application] = $this->createComplianceApplication(['status' => DeveloperComplianceApplication::STATUS_UNDER_REVIEW]);
        $document = $this->createDocument($application, [
            'verification_status' => DeveloperComplianceDocument::STATUS_ACCEPTED,
            'reviewed_by' => $admin->getKey(),
            'reviewed_at' => now(),
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson("/api/admin/developer/compliance/applications/{$application->id}/approve", [
                'review_notes' => 'Business and supporting evidence reviewed.',
            ])
            ->assertOk();

        $this->assertSame(DeveloperComplianceApplication::STATUS_APPROVED, $application->fresh()->status);
        $this->assertSame(DeveloperAccount::LIVE_APPROVED, $account->fresh()->live_access_status);
        $this->assertSame($admin->getKey(), $application->fresh()->reviewed_by);
        $this->assertNotNull($application->fresh()->reviewed_at);
        $this->assertSame(DeveloperComplianceDocument::STATUS_ACCEPTED, $document->fresh()->verification_status);
        $this->assertDatabaseHas('activity_logs', ['user_id' => $admin->getKey(), 'event' => 'developer.compliance.application_approved']);
        $audit = \App\Models\ActivityLog::query()->where('event', 'developer.compliance.application_approved')->latest('id')->firstOrFail();
        $this->assertSame(DeveloperComplianceApplication::STATUS_UNDER_REVIEW, $audit->metadata['before']['application_status']);
        $this->assertSame(DeveloperComplianceApplication::STATUS_APPROVED, $audit->metadata['after']['application_status']);
        $this->assertSame(DeveloperAccount::LIVE_UNDER_REVIEW, $audit->metadata['before']['live_access_status']);
        $this->assertSame(DeveloperAccount::LIVE_APPROVED, $audit->metadata['after']['live_access_status']);
    }

    public function test_admin_can_request_information_and_applicant_can_submit_response(): void
    {
        $admin = $this->createReadyUser(['is_admin' => true]);
        $owner = $this->createReadyUser();
        ['account' => $account, 'application' => $application] = $this->createComplianceApplication([], $owner);

        $this->withToken($this->issueToken($admin))
            ->postJson("/api/admin/developer/compliance/applications/{$application->id}/request-information", [
                'request' => 'Please clarify the source of funds and your user verification process.',
            ])
            ->assertOk();

        $this->assertSame(DeveloperComplianceApplication::STATUS_ADDITIONAL_INFORMATION_REQUIRED, $application->fresh()->status);
        $this->assertSame(DeveloperAccount::LIVE_ADDITIONAL_INFORMATION_REQUIRED, $account->fresh()->live_access_status);

        $this->withToken($this->issueToken($owner))
            ->postJson('/api/developer/compliance/additional-information', [
                'response' => 'We have documented the source of funds and implemented user verification procedures for the relevant jurisdictions.',
            ])
            ->assertOk();

        $this->assertSame(DeveloperComplianceApplication::STATUS_UNDER_REVIEW, $application->fresh()->status);
        $this->assertNotNull($application->fresh()->additional_information_submitted_at);
        $this->assertNotNull($application->fresh()->additional_information_response);
        $this->assertSame(DeveloperAccount::LIVE_UNDER_REVIEW, $account->fresh()->live_access_status);
    }

    public function test_admin_rejection_never_grants_live_access(): void
    {
        $admin = $this->createReadyUser(['is_admin' => true]);
        ['account' => $account, 'application' => $application] = $this->createComplianceApplication();

        $this->withToken($this->issueToken($admin))
            ->postJson("/api/admin/developer/compliance/applications/{$application->id}/reject", [
                'rejection_reason' => 'The submitted business information could not be verified.',
            ])
            ->assertOk();

        $this->assertSame(DeveloperComplianceApplication::STATUS_REJECTED, $application->fresh()->status);
        $this->assertSame(DeveloperAccount::LIVE_REJECTED, $account->fresh()->live_access_status);
        $this->assertFalse($account->fresh()->canUseLiveApi());
        $this->assertDatabaseHas('activity_logs', ['user_id' => $admin->getKey(), 'event' => 'developer.compliance.application_rejected']);
    }

    public function test_admin_cannot_approve_a_suspended_developer_account(): void
    {
        $admin = $this->createReadyUser(['is_admin' => true]);
        ['account' => $account, 'application' => $application] = $this->createComplianceApplication(['status' => DeveloperComplianceApplication::STATUS_UNDER_REVIEW]);
        $account->forceFill(['status' => DeveloperAccount::STATUS_SUSPENDED])->save();

        $this->withToken($this->issueToken($admin))
            ->postJson("/api/admin/developer/compliance/applications/{$application->id}/approve")
            ->assertStatus(409);

        $this->assertSame(DeveloperComplianceApplication::STATUS_UNDER_REVIEW, $application->fresh()->status);
        $this->assertFalse($account->fresh()->canUseLiveApi());
    }

    public function test_admin_can_list_and_inspect_compliance_applications(): void
    {
        $admin = $this->createReadyUser(['is_admin' => true]);
        ['application' => $application] = $this->createComplianceApplication();

        $this->withToken($this->issueToken($admin))
            ->getJson('/api/admin/developer/compliance/applications')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $application->id);

        $this->withToken($this->issueToken($admin))
            ->getJson("/api/admin/developer/compliance/applications/{$application->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $application->id)
            ->assertJsonStructure(['data' => ['developer', 'documents']]);
    }

    private function createReadyUser(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ], $overrides));
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }

    private function createComplianceApplication(array $overrides = [], ?User $owner = null): array
    {
        $owner ??= $this->createReadyUser();
        $applicationStatus = $overrides['status'] ?? DeveloperComplianceApplication::STATUS_SUBMITTED;
        $liveAccessStatus = match ($applicationStatus) {
            DeveloperComplianceApplication::STATUS_UNDER_REVIEW => DeveloperAccount::LIVE_UNDER_REVIEW,
            DeveloperComplianceApplication::STATUS_ADDITIONAL_INFORMATION_REQUIRED => DeveloperAccount::LIVE_ADDITIONAL_INFORMATION_REQUIRED,
            DeveloperComplianceApplication::STATUS_APPROVED => DeveloperAccount::LIVE_APPROVED,
            DeveloperComplianceApplication::STATUS_REJECTED => DeveloperAccount::LIVE_REJECTED,
            default => DeveloperAccount::LIVE_PENDING,
        };

        $account = DeveloperAccount::create([
            'user_id' => $owner->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => $liveAccessStatus,
            'live_requested_at' => now(),
        ]);

        $application = DeveloperComplianceApplication::create(array_merge([
            'developer_account_id' => $account->id,
            'applicant_type' => DeveloperComplianceApplication::APPLICANT_BUSINESS,
            'business_name' => 'Example Payments Ltd',
            'business_type' => 'Fintech',
            'business_registration_status' => 'Registered company',
            'business_registration_number' => 'REG-12345',
            'registration_country' => 'Cameroon',
            'operating_country' => 'Cameroon',
            'contact_phone' => '+237600000000',
            'business_description' => str_repeat('A registered technology business providing payment infrastructure. ', 2),
            'intended_use_case' => str_repeat('The business intends to integrate AFRIK Bitcoin payment services for merchants. ', 2),
            'expected_monthly_volume' => '$10,000 - $50,000',
            'operating_countries' => ['Cameroon'],
            'target_user_types' => ['Businesses', 'Merchants'],
            'requested_services' => ['Bitcoin payment integration'],
            'compliance_answers' => ['legal_operation' => 'Yes'],
            'status' => DeveloperComplianceApplication::STATUS_SUBMITTED,
            'submitted_at' => now(),
            'terms_accepted_at' => now(),
        ], $overrides));

        return compact('owner', 'account', 'application');
    }

    private function createDocument(DeveloperComplianceApplication $application, array $overrides = []): DeveloperComplianceDocument
    {
        return DeveloperComplianceDocument::create(array_merge([
            'application_id' => $application->id,
            'document_type' => 'business_registration',
            'original_filename' => 'registration.pdf',
            'storage_disk' => 'local',
            'storage_path' => 'developer-compliance/test/registration.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1024,
            'sha256' => hash('sha256', 'test-document'),
            'verification_status' => DeveloperComplianceDocument::STATUS_PENDING,
        ], $overrides));
    }
}
