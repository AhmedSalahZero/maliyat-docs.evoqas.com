<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FeedbackMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// ══════════════════════════════════════════════════════════════════
//  Questions & Recommendations (أسئلة وتوصيات)
//
//  A company user sends a message from the top bar; the super admin
//  follows it up and may reply; the user sees the reply.
// ══════════════════════════════════════════════════════════════════
class FeedbackTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::factory()->create();
        $this->user    = User::factory()->companyAdmin($this->company)->create(['email' => 'owner@nilestar.test']);
    }

    private function send(array $data = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user)->postJson('/app/feedback', array_merge([
            'mobile'  => '+20 100 123 4567',
            'message' => 'Can you add a barcode scanner for sales?',
        ], $data));
    }

    public function test_a_user_can_send_a_message(): void
    {
        $this->send()->assertCreated();

        $this->assertDatabaseHas('feedback_messages', [
            'user_id'    => $this->user->id,
            'company_id' => $this->company->id,
            'mobile'     => '+20 100 123 4567',
            'status'     => 'new',
        ]);
    }

    public function test_the_email_is_always_the_users_own(): void
    {
        $this->send(['email' => 'someone.else@example.com'])->assertCreated();

        $this->assertSame('owner@nilestar.test', FeedbackMessage::firstOrFail()->email);
    }

    public function test_the_mobile_number_is_optional(): void
    {
        $this->send(['mobile' => null])->assertCreated();
        $this->assertNull(FeedbackMessage::firstOrFail()->mobile);
    }

    public function test_an_empty_or_tiny_message_is_refused(): void
    {
        $this->send(['message' => ''])->assertJsonValidationErrors('message');
        $this->send(['message' => 'hi'])->assertJsonValidationErrors('message');
        $this->assertSame(0, FeedbackMessage::count());
    }

    public function test_a_bad_mobile_number_is_refused(): void
    {
        $this->send(['mobile' => 'call me maybe'])->assertJsonValidationErrors('mobile');
    }

    public function test_a_very_long_message_is_refused(): void
    {
        $this->send(['message' => str_repeat('a', 2001)])->assertJsonValidationErrors('message');
    }

    public function test_a_guest_cannot_send(): void
    {
        $this->postJson('/app/feedback', ['message' => 'Hello there'])->assertUnauthorized();
    }

    public function test_a_user_sees_only_their_own_messages(): void
    {
        $this->send(['message' => 'My own question here']);

        $colleague = User::factory()->employee($this->company)->create();
        $this->send(['message' => 'The colleague asks this'], $colleague);

        $mine = $this->actingAs($this->user)->getJson('/app/feedback')->assertOk()->json('messages');

        $this->assertCount(1, $mine);
        $this->assertSame('My own question here', $mine[0]['message']);
    }

    public function test_the_last_mobile_number_is_offered_again(): void
    {
        $this->send();

        $this->actingAs($this->user)->getJson('/app/feedback')->assertJsonPath('last_mobile', '+20 100 123 4567');
    }

    public function test_the_super_admin_sees_every_message_with_its_company(): void
    {
        $this->send();
        $other = Company::factory()->create(['name' => 'Delta Foods']);
        $this->send(['message' => 'Question from another company'], User::factory()->companyAdmin($other)->create());

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get('/admin/feedback')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Feedback/Index')
                ->has('rows.data', 2)
                ->where('counts.new', 2));
    }

    public function test_the_admin_list_can_be_filtered_by_status_and_searched(): void
    {
        $this->send(['message' => 'Alpha question about invoices']);
        $this->send(['message' => 'Beta question about reports']);
        FeedbackMessage::where('message', 'like', 'Beta%')->update(['status' => 'done']);

        $admin = $this->actingAs(User::factory()->superAdmin()->create());

        $admin->get('/admin/feedback?status=done')->assertInertia(fn ($p) => $p->has('rows.data', 1)->where('rows.data.0.message', 'Beta question about reports'));
        $admin->get('/admin/feedback?q=Alpha')->assertInertia(fn ($p) => $p->has('rows.data', 1)->where('rows.data.0.message', 'Alpha question about invoices'));
    }

    public function test_a_company_user_cannot_open_the_admin_inbox_or_reply(): void
    {
        $this->send();
        $id = FeedbackMessage::firstOrFail()->id;

        $this->actingAs($this->user)->get('/admin/feedback')->assertForbidden();
        $this->actingAs($this->user)->patch("/admin/feedback/{$id}", ['status' => 'done', 'admin_reply' => 'hacked'])->assertForbidden();
        $this->assertNull(FeedbackMessage::firstOrFail()->admin_reply);
    }

    public function test_a_reply_reaches_the_user_and_counts_as_unread_until_read(): void
    {
        $this->send();
        $id = FeedbackMessage::firstOrFail()->id;

        $this->actingAs(User::factory()->superAdmin()->create())
            ->patch("/admin/feedback/{$id}", ['status' => 'done', 'admin_reply' => 'Yes, it is planned for January.'])
            ->assertSessionHasNoErrors();

        $json = $this->actingAs($this->user)->getJson('/app/feedback')->assertOk();
        $json->assertJsonPath('unread', 1)
            ->assertJsonPath('messages.0.reply', 'Yes, it is planned for January.')
            ->assertJsonPath('messages.0.status', 'done')
            ->assertJsonPath('messages.0.unread', true);

        $this->actingAs($this->user)->postJson('/app/feedback/seen')->assertOk();
        $this->actingAs($this->user)->getJson('/app/feedback')->assertJsonPath('unread', 0);
    }

    public function test_changing_only_the_status_does_not_make_an_old_reply_unread_again(): void
    {
        $this->send();
        $message = FeedbackMessage::firstOrFail();
        $admin   = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->patch("/admin/feedback/{$message->id}", ['status' => 'in_progress', 'admin_reply' => 'Looking into it.']);
        $this->actingAs($this->user)->postJson('/app/feedback/seen');

        $this->actingAs($admin)->patch("/admin/feedback/{$message->id}", ['status' => 'done', 'admin_reply' => 'Looking into it.']);

        $this->actingAs($this->user)->getJson('/app/feedback')->assertJsonPath('unread', 0)->assertJsonPath('messages.0.status', 'done');
    }

    public function test_a_new_reply_is_unread_again(): void
    {
        $this->send();
        $message = FeedbackMessage::firstOrFail();
        $admin   = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->patch("/admin/feedback/{$message->id}", ['status' => 'in_progress', 'admin_reply' => 'First answer.']);
        $this->actingAs($this->user)->postJson('/app/feedback/seen');
        $this->actingAs($admin)->patch("/admin/feedback/{$message->id}", ['status' => 'done', 'admin_reply' => 'Better answer.']);

        $this->actingAs($this->user)->getJson('/app/feedback')->assertJsonPath('unread', 1);
    }

    public function test_an_unknown_status_is_refused(): void
    {
        $this->send();
        $id = FeedbackMessage::firstOrFail()->id;

        $this->actingAs(User::factory()->superAdmin()->create())
            ->patch("/admin/feedback/{$id}", ['status' => 'banana'])
            ->assertSessionHasErrors('status');
    }

    public function test_another_users_replies_are_not_marked_read_by_me(): void
    {
        $this->send();
        $message = FeedbackMessage::firstOrFail();
        $this->actingAs(User::factory()->superAdmin()->create())->patch("/admin/feedback/{$message->id}", ['status' => 'done', 'admin_reply' => 'Answer']);

        $colleague = User::factory()->employee($this->company)->create();
        $this->actingAs($colleague)->postJson('/app/feedback/seen')->assertOk();

        $this->actingAs($this->user)->getJson('/app/feedback')->assertJsonPath('unread', 1);
    }

    public function test_the_button_texts_exist_in_both_languages(): void
    {
        $bundle = file_get_contents(resource_path('js/lang/appTranslations.js'));

        $this->assertStringContainsString("feedback_title: 'Questions & Recommendations'", $bundle);
        $this->assertStringContainsString("feedback_title: 'أسئلة وتوصيات'", $bundle);
    }
}
