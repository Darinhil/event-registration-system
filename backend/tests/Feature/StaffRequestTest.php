<?php

namespace Tests\Feature;

use App\Models\PublicHoliday;
use App\Models\StaffRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $officer;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->officer = User::factory()->create(['role' => 'officer_1']);
        $this->manager = User::factory()->create(['role' => 'manager']);
    }

    private function leave(array $overrides = []): array
    {
        return ['type' => 'leave', 'approver_id' => $this->manager->id, 'details' => ['leave_type' => 'annual', 'start_date' => '2030-01-04', 'end_date' => '2030-01-08', 'reason' => 'Family'], ...$overrides];
    }

    public function test_only_staff_can_use_requests(): void
    {
        $this->getJson('/api/me/requests')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create(['role' => 'attendee']));
        $this->postJson('/api/me/requests', $this->leave())->assertForbidden();
    }

    public function test_leave_is_saved_and_counts_only_working_days(): void
    {
        PublicHoliday::create(['date' => '2030-01-07', 'name' => 'Holiday']);
        Sanctum::actingAs($this->officer);

        // Fri 4 Jan to Tue 8 Jan 2030, minus the weekend and the holiday.
        $this->postJson('/api/me/requests', $this->leave())->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.details.working_days', 2)->assertJsonPath('data.approver', $this->manager->name);

        $this->getJson('/api/me/requests')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.type', 'leave')->assertJsonPath('data.0.can_cancel', true);
    }

    public function test_leave_on_a_weekend_only_is_rejected(): void
    {
        Sanctum::actingAs($this->officer);

        $this->postJson('/api/me/requests', $this->leave(['details' => ['leave_type' => 'annual', 'start_date' => '2030-01-05', 'end_date' => '2030-01-06']]))->assertStatus(422)->assertJsonValidationErrors('details.end_date');
    }

    public function test_each_request_type_is_validated_and_saved(): void
    {
        Sanctum::actingAs($this->officer);
        $base = ['approver_id' => $this->manager->id];

        // The Travel Application Form: the first traveller is required, the other rows only for group trips.
        $this->postJson('/api/me/requests', [...$base, 'type' => 'travel', 'details' => ['staff_members' => [['full_name' => 'Dara']]]])->assertStatus(422)
            ->assertJsonValidationErrors(['details.purpose', 'details.staff_members.0.destination', 'details.staff_members.0.departure_date', 'details.transportation_methods']);
        $travel = ['purpose' => 'Workshop', 'project_name' => 'CREFA', 'transportation_methods' => ['Office Car', 'Boat/Taxi'], 'staff_members' => [
            ['full_name' => 'Dara', 'position' => 'Officer', 'destination' => 'Siem Reap', 'departure_date' => '2030-02-01', 'return_date' => '2030-02-03'],
            ['full_name' => 'Sophea', 'position' => 'Assistant', 'destination' => 'Siem Reap', 'departure_date' => '2030-02-01', 'return_date' => '2030-02-03'],
            ['full_name' => '', 'position' => '', 'destination' => '', 'departure_date' => '', 'return_date' => ''],
        ]];
        $this->postJson('/api/me/requests', [...$base, 'type' => 'travel', 'details' => [...$travel, 'transportation_methods' => ['Rocket']]])->assertJsonValidationErrors('details.transportation_methods.0');
        $this->postJson('/api/me/requests', [...$base, 'type' => 'travel', 'details' => [...$travel, 'staff_members' => [[...$travel['staff_members'][0], 'return_date' => '2030-01-31']]]])->assertJsonValidationErrors('details.staff_members.0.return_date');
        $this->postJson('/api/me/requests', [...$base, 'type' => 'travel', 'details' => $travel])->assertCreated()
            ->assertJsonPath('data.summary', 'Siem Reap · 1 Feb 2030 · 2 people')
            ->assertJsonPath('data.details.staff_members.1.full_name', 'Sophea')
            ->assertJsonPath('data.details.transportation_methods', ['Office Car', 'Boat/Taxi']);
        // Requests sent on the older form still show their summary.
        $old = StaffRequest::create(['user_id' => $this->officer->id, 'type' => 'travel', 'approver_id' => $this->manager->id, 'status' => 'pending', 'details' => ['purpose' => 'Visit', 'destination' => 'Kampot', 'start_date' => '2029-05-01', 'end_date' => '2029-05-02', 'transport' => 'Bus']]);
        $this->assertContains('Kampot · 1 May 2029', collect($this->getJson('/api/me/requests')->json('data'))->where('id', $old->id)->pluck('summary')->all());

        $this->postJson('/api/me/requests', [...$base, 'type' => 'fuel', 'details' => ['vehicle' => 'Car-001', 'month' => 2, 'year' => 2030, 'records' => []]])->assertStatus(422)->assertJsonValidationErrors('details.records');
        $this->postJson('/api/me/requests', [...$base, 'type' => 'fuel', 'details' => ['vehicle' => 'Car-001', 'month' => 2, 'year' => 2030, 'records' => [['date' => '2030-02-02', 'mileage' => 1000, 'liters' => 30, 'cost' => 36.5]]]])->assertCreated()->assertJsonPath('data.summary', 'Car-001 · Feb 2030 · $36.50');

        $this->postJson('/api/me/requests', [...$base, 'type' => 'purchase', 'details' => ['purpose' => 'Supplies', 'items' => [['description' => '', 'quantity' => 0, 'unit_cost' => 1]]]])->assertStatus(422)->assertJsonValidationErrors(['details.items.0.description', 'details.items.0.quantity']);
        $this->postJson('/api/me/requests', [...$base, 'type' => 'purchase', 'details' => ['purpose' => 'Supplies', 'items' => [['description' => 'Paper', 'quantity' => 2, 'unit_cost' => 4.5]]]])->assertCreated()->assertJsonPath('data.summary', 'Supplies · $9.00');
    }

    public function test_only_validated_details_are_stored_and_working_days_are_server_computed(): void
    {
        Sanctum::actingAs($this->officer);

        $id = $this->postJson('/api/me/requests', $this->leave(['details' => ['leave_type' => 'sick', 'start_date' => '2030-01-04', 'end_date' => '2030-01-04', 'working_days' => 99, 'staff_name' => 'Staff Member', 'position' => 'Officer', 'junk' => 'x']]))->assertCreated()->json('data.id');

        $details = StaffRequest::find($id)->details;
        $this->assertSame(1, $details['working_days']);
        $this->assertSame('Staff Member', $details['staff_name']);
        $this->assertSame('Officer', $details['position']);
        $this->assertArrayNotHasKey('junk', $details);
    }

    public function test_the_approver_must_be_a_supervisor_and_not_yourself(): void
    {
        Sanctum::actingAs($this->manager);
        $this->postJson('/api/me/requests', $this->leave())->assertStatus(422)->assertJsonValidationErrors('approver_id');

        Sanctum::actingAs($this->officer);
        $this->postJson('/api/me/requests', $this->leave(['approver_id' => User::factory()->create(['role' => 'officer_3'])->id]))->assertStatus(422)->assertJsonValidationErrors('approver_id');
        $this->postJson('/api/me/requests', $this->leave(['approver_id' => null]))->assertStatus(422)->assertJsonValidationErrors('approver_id');
    }

    public function test_supervisor_approves_or_rejects_with_a_reason(): void
    {
        Sanctum::actingAs($this->officer);
        $id = $this->postJson('/api/me/requests', $this->leave())->json('data.id');
        $this->postJson("/api/requests/{$id}/decision", ['decision' => 'approved'])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'manager']));
        $this->postJson("/api/requests/{$id}/decision", ['decision' => 'approved'])->assertForbidden();

        Sanctum::actingAs($this->manager);
        $this->getJson('/api/me/requests/approvals')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.can_decide', true)->assertJsonPath('data.0.staff', $this->officer->name);
        $this->postJson("/api/requests/{$id}/decision", ['decision' => 'rejected'])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->postJson("/api/requests/{$id}/decision", ['decision' => 'rejected', 'note' => 'Busy week'])->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.reviewed_by', $this->manager->name);
        $this->postJson("/api/requests/{$id}/decision", ['decision' => 'approved'])->assertStatus(422);
    }

    public function test_a_pending_request_can_be_cancelled_only_by_its_owner(): void
    {
        Sanctum::actingAs($this->officer);
        $id = $this->postJson('/api/me/requests', $this->leave())->json('data.id');

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/requests/{$id}/cancel")->assertForbidden();
        $this->getJson('/api/me/requests')->assertJsonCount(0, 'data');

        Sanctum::actingAs($this->officer);
        $this->postJson("/api/requests/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/requests/{$id}/cancel")->assertStatus(422);
    }

    public function test_profile_changes_go_to_any_master_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($this->officer);
        $id = $this->postJson('/api/me/requests', ['type' => 'profile_change', 'details' => ['field' => 'First name', 'value' => 'Sokha', 'reason' => 'Spelling']])->assertCreated()->assertJsonPath('data.approver', 'HR')->json('data.id');

        Sanctum::actingAs($this->manager);
        $this->getJson('/api/me/requests/approvals')->assertJsonCount(0, 'data');

        Sanctum::actingAs($admin);
        $this->getJson('/api/me/requests/approvals')->assertJsonCount(1, 'data');
        $this->postJson("/api/requests/{$id}/decision", ['decision' => 'approved'])->assertOk();
    }

    public function test_attachments_are_private(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->officer);
        $id = $this->post('/api/me/requests', [...$this->leave(), 'attachment' => UploadedFile::fake()->create('note.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.attachment_name', 'note.pdf')->json('data.id');
        $this->get("/api/requests/{$id}/attachment")->assertOk();

        Sanctum::actingAs(User::factory()->create(['role' => 'officer_2']));
        $this->getJson("/api/requests/{$id}/attachment")->assertForbidden();

        Sanctum::actingAs($this->manager);
        $this->get("/api/requests/{$id}/attachment")->assertOk();
    }

    public function test_personnel_profile_saves_as_a_draft_and_submits_when_complete(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->officer);
        $this->getJson('/api/me/personnel-profile')->assertOk()->assertJsonPath('data.profile', null);

        $this->putJson('/api/me/personnel-profile', ['profile' => ['gender' => 'Female', 'junk' => 'x']])->assertOk()->assertJsonPath('data.profile.gender', 'Female')->assertJsonPath('data.submitted_at', null)->assertJsonMissingPath('data.profile.junk');
        $extended = [
            'gender' => 'Female',
            'education' => [['start_date' => '2012-01-01', 'end_date' => '2016-01-01', 'institution' => 'RUPP', 'degree' => 'BA', 'major' => 'English']],
            'trainingCourses' => [['course_title' => 'First aid', 'start_date' => '2024-01-01', 'end_date' => '2024-01-02', 'provider' => 'Red Cross']],
            'expertise' => ['Project management'],
            'experience' => [['from' => '2017-01-01', 'to' => '2020-01-01', 'position' => 'Officer', 'organisation' => 'NGO', 'project_title' => 'Health', 'job_description' => 'Managed field work']],
            'motherTongue' => 'Khmer',
            'languages' => [['language' => 'English', 'reading' => 'Good', 'writing' => 'Fair', 'speaking' => 'Good', 'understanding' => 'Fluent']],
            'geographicExperience' => [['country' => 'Cambodia', 'province' => 'Kampot']],
            'memberships' => [['start_date' => '2021-01-01', 'institution' => 'Association', 'role' => 'Member', 'description' => '']],
            'maritalStatus' => 'Single',
            'notes' => 'Please contact HR by email.',
            'extraDocuments' => [['key' => 'attachment-123e4567-e89b-12d3-a456-426614174000', 'title' => 'Passport', 'description' => 'Current passport', 'remark' => 'Renewal due soon']],
        ];
        $this->putJson('/api/me/personnel-profile', ['profile' => $extended])
            ->assertOk()
            ->assertJsonPath('data.profile.education.0.major', 'English')
            ->assertJsonPath('data.profile.trainingCourses.0.provider', 'Red Cross')
            ->assertJsonPath('data.profile.experience.0.project_title', 'Health')
            ->assertJsonPath('data.profile.extraDocuments.0.remark', 'Renewal due soon');

        $complete = ['gender' => 'Female', 'dob' => '1990-01-01', 'birthPlace' => 'Kampot', 'idNumber' => 'N1', 'phone' => '012345678', 'email' => 'a@example.com', 'education' => [['degree' => 'BA', 'institution' => 'RUPP', 'year' => 2012]], 'contacts' => [['name' => 'Dara', 'relationship' => 'Sister', 'phone' => '012345679']], 'declarations' => ['accurate' => true, 'updates' => true, 'consent' => true], 'signature' => 'Sokha'];

        $this->putJson('/api/me/personnel-profile', ['submit' => true, 'profile' => ['gender' => 'Female']])->assertStatus(422)->assertJsonValidationErrors(['profile.dob', 'profile.signature', 'profile.declarations.accurate']);
        $this->putJson('/api/me/personnel-profile', ['submit' => true, 'profile' => $complete])->assertStatus(422)->assertJsonValidationErrors('documents');

        $this->post('/api/me/personnel-profile/documents/id', ['file' => UploadedFile::fake()->create('id.pdf', 10, 'application/pdf'), 'title' => 'National ID', 'description' => 'Front and back', 'remark' => 'Verified'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.documents.id.name', 'id.pdf')
            ->assertJsonPath('data.documents.id.title', 'National ID')
            ->assertJsonPath('data.documents.id.description', 'Front and back')
            ->assertJsonPath('data.documents.id.remark', 'Verified')
            ->assertJsonMissingPath('data.documents.id.path');
        $this->post('/api/me/personnel-profile/documents/cv', ['file' => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated();
        $this->post('/api/me/personnel-profile/documents/nope', ['file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertNotFound();

        $submittedAt = $this->putJson('/api/me/personnel-profile', ['submit' => true, 'profile' => $complete])->assertOk()->assertJsonPath('data.documents.cv.name', 'cv.pdf')->json('data.submitted_at');
        $this->assertNotNull($submittedAt);

        // Editing afterwards needs a new submission.
        $this->putJson('/api/me/personnel-profile', ['profile' => $complete])->assertOk()->assertJsonPath('data.submitted_at', null);
    }

    public function test_personnel_profiles_are_only_visible_to_the_owner_and_hr(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->officer);
        $this->post('/api/me/personnel-profile/documents/id', ['file' => UploadedFile::fake()->create('id.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated();
        $this->get("/api/personnel-profiles/{$this->officer->id}/documents/id")->assertOk();

        Sanctum::actingAs($this->manager);
        $this->getJson("/api/admin/personnel-profiles/{$this->officer->id}")->assertForbidden();
        $this->getJson("/api/personnel-profiles/{$this->officer->id}/documents/id")->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson("/api/admin/personnel-profiles/{$this->officer->id}")->assertOk()->assertJsonPath('data.documents.id.name', 'id.pdf');
        $this->get("/api/personnel-profiles/{$this->officer->id}/documents/id")->assertOk();
    }

    public function test_the_me_response_never_contains_the_personnel_profile(): void
    {
        $this->officer->update(['personnel_profile' => ['idNumber' => 'SECRET']]);
        Sanctum::actingAs($this->officer);

        $this->assertStringNotContainsString('SECRET', $this->getJson('/api/me')->assertOk()->getContent());
    }

    public function test_disability_is_saved_as_type_and_notes(): void
    {
        Sanctum::actingAs($this->officer);

        $this->putJson('/api/me/personnel-profile', ['profile' => ['disability' => ['type' => 'V', 'notes' => 'Large print']]])->assertOk();
        $this->assertSame(['type' => 'V', 'notes' => 'Large print'], $this->officer->fresh()->personnel_profile['disability']);

        $this->putJson('/api/me/personnel-profile', ['profile' => ['disability' => ['type' => 'Z']]])->assertJsonValidationErrors('profile.disability.type');
    }

    public function test_a_draft_saves_with_a_contact_row_missing_its_phone_but_submitting_needs_it(): void
    {
        Sanctum::actingAs($this->officer);
        // The form pre-fills a contact row from the account, which may have an email but no phone.
        $contact = ['contactDetails' => [['phone' => '', 'email' => 'a@example.com', 'phoneType' => 'Primary', 'emailType' => 'Primary']]];

        $this->putJson('/api/me/personnel-profile', ['profile' => $contact])->assertOk();
        $this->putJson('/api/me/personnel-profile', ['submit' => true, 'profile' => $contact])->assertJsonValidationErrors('profile.contactDetails.0.phone');
    }

    public function test_dsa_claim_stores_both_tables_and_sums_them(): void
    {
        Sanctum::actingAs($this->officer);
        $claim = ['traveler_name' => 'Sokha', 'position' => 'Officer', 'place_of_activity' => 'Kampot', 'purpose' => 'Training',
            'dsa_rows' => [['date' => '04-Jan-30', 'description' => 'Workshop', 'rate' => 39, 'deducted' => 9], ['date' => '05-Jan-30', 'description' => 'Workshop', 'rate' => 39]],
            'transport_rows' => [['date' => '04-Jan-30', 'description' => 'Bus to Kampot', 'amount' => 12.5]]];

        $response = $this->postJson('/api/me/requests', ['type' => 'dsa_claim', 'approver_id' => $this->manager->id, 'details' => $claim])
            ->assertCreated()->assertJsonPath('data.summary', 'Kampot · $81.50');
        $this->assertCount(2, $response->json('data.details.dsa_rows'));
    }

    public function test_dsa_claim_needs_a_row_and_a_deduction_within_the_rate(): void
    {
        Sanctum::actingAs($this->officer);
        $claim = ['traveler_name' => 'Sokha', 'position' => 'Officer', 'place_of_activity' => 'Kampot', 'purpose' => 'Training'];

        $this->postJson('/api/me/requests', ['type' => 'dsa_claim', 'approver_id' => $this->manager->id, 'details' => $claim])
            ->assertJsonValidationErrors(['details.dsa_rows', 'details.transport_rows']);
        $this->postJson('/api/me/requests', ['type' => 'dsa_claim', 'approver_id' => $this->manager->id, 'details' => [...$claim, 'dsa_rows' => [['date' => '04-Jan-30', 'description' => 'Workshop', 'rate' => 30, 'deducted' => 40]]]])
            ->assertJsonValidationErrors('details.dsa_rows.0.deducted');
    }

    public function test_transportation_claim_is_saved(): void
    {
        Sanctum::actingAs($this->officer);

        $this->postJson('/api/me/requests', ['type' => 'transportation_claim', 'approver_id' => $this->manager->id, 'details' => ['purpose' => 'Visit', 'destination' => 'Kampot', 'start_date' => '2030-01-04', 'end_date' => '2030-01-05', 'transport' => 'Car', 'distance' => 150, 'fuel_cost' => 20, 'tolls' => 2.5]])
            ->assertCreated()->assertJsonPath('data.summary', 'Kampot · 150.0 km · $22.50');
    }
}
