<?php

namespace Tests\Feature;

use App\Http\Controllers\ConfigDataController;
use App\Models\AdminUser;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Needs the LOCAL shaotal_admin_test database with sql/config_data.sql applied; everything is rolled back. */
class ConfigDataTest extends TestCase
{
    use DatabaseTransactions;

    private AdminUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->admin = AdminUser::firstOrFail();
        $this->actingAs($this->admin, 'admin');
    }

    private function raw(string $key): ?string
    {
        return DB::table('config_data')->where('key', $key)->value('data');
    }

    private function add(string $key, string $data)
    {
        return $this->post('/storefront-config', ['key' => $key, 'data' => $data]);
    }

    public function test_sql_file_still_seeds_the_19_keys_and_the_local_table_has_them(): void
    {
        $sql = file_get_contents(base_path('sql/config_data.sql'));
        preg_match_all("/^\('([a-z_]+)', '(.*)', 1\),?$/m", $sql, $m, PREG_SET_ORDER);
        $this->assertCount(19, $m);
        foreach ($m as [, , $json]) {
            json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        }
        $this->assertSame(0, DB::table('config_data')->whereIn('key', array_column($m, 1))->count() - 19, 'all 19 seeded keys present');
    }

    public function test_list_layout_title_type_preview_and_modified_by(): void
    {
        DB::table('config_data')->where('key', 'gift_wrap_base_fee')->update(['modified_by' => $this->admin->id, 'modified_at' => '2026-03-04 15:06:07']);

        $html = $this->get('/storefront-config')->assertOk()->assertSee('Add Configuration')->assertSee('Customer Cancellable Statuses')->assertSee('customer_cancellable_statuses')
            ->assertSee('Approved Info Pages')->assertSee('At: Mar 04, 2026 03:06 PM')->assertSee($this->admin->name)->assertDontSee('Last Modified')->getContent();
        $this->assertMatchesRegularExpression('/<th>Key<\/th><th>Type<\/th><th>Value<\/th><th>Modified By<\/th>/', $html);
        $this->assertStringNotContainsString('pagination', $html);

        foreach (['string' => ['online_payment_balance_terms', 'String', 'is never charged automatically'], 'number' => ['gift_wrap_base_fee', 'Number', '1.99'], 'bool' => ['pickup_enabled', 'Boolean', 'true'],
            'null' => ['returns_window_days', 'Null', 'null'], 'list' => ['payment_methods', 'List', '["card","cod"]'], 'object' => ['contact_details', 'Object', '"email":null']] as [$k, $type, $text]) {
            [$t, $p] = ConfigDataController::describe(DB::table('config_data')->where('key', $k)->value('data'));
            $this->assertSame($type, $t, $k);
            $this->assertStringContainsString($text, str_replace(': ', ':', str_replace(', ', ',', $p)), $k);
        }
        $this->assertStringNotContainsString('&quot;The remaining', $html, 'strings show their text, not raw JSON quotes');
    }

    public function test_all_rows_are_listed_without_pagination(): void
    {
        foreach (range(1, 60) as $i) {
            DB::table('config_data')->insert(['key' => 'bulk_row_'.str_pad($i, 2, '0', STR_PAD_LEFT), 'data' => '"v"', 'modified_by' => 1]);
        }
        $html = $this->get('/storefront-config')->assertOk()->getContent();
        $this->assertSame(DB::table('config_data')->count(), substr_count($html, '>Edit</a>'));
        $this->assertStringContainsString('bulk_row_60', $html);
        $this->assertStringNotContainsString('page-link', $html);
    }

    public function test_live_search_partial_matches_keys_and_json_values(): void
    {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->add('search_target', '{"links":["https://example.com/needle-in-array"],"n":{"deep":"hay stack"}}');

        $byKey = $this->get('/storefront-config?partial=1&q=gift_wrap', $ajax)->assertOk();
        $byKey->assertSee('gift_wrap_base_fee')->assertDontSee('pickup_location')->assertDontSee('<html', false);
        $this->get('/storefront-config?partial=1&q=needle-in', $ajax)->assertSee('search_target')->assertDontSee('gift_wrap_base_fee');
        $this->get('/storefront-config?partial=1&q=hay st', $ajax)->assertSee('search_target');
        $this->get('/storefront-config?partial=1&q=West Croydon', $ajax)->assertSee('pickup_location');
        $this->get('/storefront-config?partial=1&q=zzzz_none', $ajax)->assertSee('No configuration matches');
        $this->get('/storefront-config?partial=1&q=', $ajax)->assertSee('search_target')->assertSee('pickup_location');
        $this->get('/storefront-config?q=50%25_', $ajax)->assertOk()->assertSee('<html', false); // not partial -> full page; % and _ are literals
        $this->get('/storefront-config?partial=1&q=%25', $ajax)->assertSee('No configuration matches');
    }

    public function test_any_new_key_can_be_added_with_every_json_type(): void
    {
        $cases = [
            'social_facebook' => '"https://facebook.com/example"', 'contact_email' => '"info@example.com"', 'pickup_enabled_2' => 'true',
            'some_number' => '12.5', 'some_zero' => '0', 'some_null' => 'null', 'some_false' => 'false',
            'payment_methods_2' => '["card","cod"]', 'future_storefront_key' => '{"label":"Free Pickup","details":null}',
            'unicode_text' => '"Free Pickup – West Croydon"',
        ];
        foreach ($cases as $key => $json) {
            $this->add($key, $json)->assertSessionHasNoErrors()->assertRedirect('/storefront-config');
            $row = DB::table('config_data')->where('key', $key)->first();
            $this->assertEquals(json_decode($json), json_decode($row->data), $key);
            $this->assertSame($this->admin->id, (int) $row->modified_by);
            $this->assertNotNull($row->modified_at);
        }
        $this->get('/storefront-config?q=future_storefront')->assertSee('future_storefront_key');
    }

    public function test_invalid_json_is_rejected_not_converted_to_a_string(): void
    {
        $before = DB::table('config_data')->count();
        foreach (['info@example.com', 'hello world', '{bad}', '["a",]', "{'a':1}", 'True', 'undefined', '', '   '] as $i => $bad) {
            $this->add('bad_json_'.$i, $bad)->assertSessionHasErrors('data');
        }
        $this->assertSame($before, DB::table('config_data')->count());

        $before = $this->raw('pickup_enabled');
        $this->put('/storefront-config/pickup_enabled', ['data' => 'yes'])->assertSessionHasErrors('data');
        $this->put('/storefront-config/pickup_enabled', ['data' => ''])->assertSessionHasErrors('data');
        $this->assertSame($before, $this->raw('pickup_enabled'));
    }

    public function test_key_must_be_lowercase_snake_case_and_unique_and_never_overwrites(): void
    {
        foreach (['Contact_Email', 'contact-email', 'contact email', '_x', 'x_', 'a__b', '1abc', '', str_repeat('a', 101)] as $bad) {
            $this->add($bad, '1')->assertSessionHasErrors('key');
        }
        $this->add('new_key_1', '1')->assertSessionHasNoErrors();
        $this->add('new_key_1', '2')->assertSessionHasErrors('key');
        $this->assertSame('1', $this->raw('new_key_1'));

        $existing = $this->raw('pickup_enabled');
        $this->add('pickup_enabled', 'false')->assertSessionHasErrors('key');
        $this->assertSame($existing, $this->raw('pickup_enabled'));
    }

    public function test_edit_updates_data_and_audit_but_never_the_key(): void
    {
        $this->add('edit_me', '"old"');
        DB::table('config_data')->where('key', 'edit_me')->update(['modified_by' => null, 'modified_at' => '2020-01-01 00:00:00']);

        $this->get('/storefront-config/edit_me/edit')->assertOk()->assertSee('The key cannot be changed')->assertSee('Current value')->assertSee('old');
        $this->put('/storefront-config/edit_me', ['key' => 'renamed', 'data' => '{"a":[1,2]}'])->assertSessionHasNoErrors()->assertRedirect('/storefront-config');

        $row = DB::table('config_data')->where('key', 'edit_me')->first();
        $this->assertEquals(json_decode('{"a":[1,2]}'), json_decode($row->data));
        $this->assertSame($this->admin->id, (int) $row->modified_by);
        $this->assertGreaterThan('2020-01-01', $row->modified_at);
        $this->assertSame(0, DB::table('config_data')->where('key', 'renamed')->count());
        $this->get('/storefront-config/nope_missing/edit')->assertNotFound();
        $this->put('/storefront-config/nope_missing', ['data' => '1'])->assertNotFound();
    }

    public function test_existing_seeded_entries_are_untouched_by_adding_and_rows_cannot_be_deleted(): void
    {
        $before = DB::table('config_data')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->add('another_new_key', '"x"');
        $after = DB::table('config_data')->where('key', '!=', 'another_new_key')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertSame($before, $after);

        $this->delete('/storefront-config/pickup_enabled')->assertStatus(405);
        $this->delete('/storefront-config/pickup_enabled/edit')->assertStatus(405);
        $this->assertSame(count($before) + 1, DB::table('config_data')->count());
    }

    public function test_access_control(): void
    {
        auth('admin')->logout();
        $this->get('/storefront-config')->assertRedirect('/login');
        $this->get('/storefront-config/create')->assertRedirect('/login');
        $this->add('guest_key', '1')->assertRedirect('/login');
        $this->put('/storefront-config/pickup_enabled', ['data' => 'false'])->assertRedirect('/login');

        $this->admin->forceFill(['status' => 'inactive']);
        $this->actingAs($this->admin, 'admin');
        $this->get('/storefront-config')->assertForbidden();
        $this->add('inactive_key', '1')->assertForbidden();
        $this->assertSame(0, DB::table('config_data')->whereIn('key', ['guest_key', 'inactive_key'])->count());
    }

    public function test_create_form_renders(): void
    {
        $this->get('/storefront-config/create')->assertOk()->assertSee('Add Configuration')->assertSee('Data (JSON)');
    }

    /** Static check only: the new-keys SQL is never executed by tests. */
    public function test_new_keys_sql_matches_the_audit_and_is_safe(): void
    {
        $audit = json_decode(implode('', array_slice(file(base_path('docs/config-data-audit.md')), 63, 45)), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(22, $audit);
        $sql = file_get_contents(base_path('sql/config_data_new_keys.sql'));

        // the 18 plain rows are byte-for-byte the audit values (after SQL quote un-escaping)
        preg_match_all("/^\('([a-z_]+)', '(.*)', 1\),?$/m", $sql, $m, PREG_SET_ORDER);
        $this->assertCount(18, $m);
        foreach ($m as [, $key, $json]) {
            $this->assertEquals($audit[$key], json_decode(str_replace("''", "'", $json), true, 512, JSON_THROW_ON_ERROR), $key);
        }
        // the other 4 keys are written by their own statements; every one of the 22 appears
        foreach (['header_logo', 'footer_logo', 'seo_default_share_image', 'social_links'] as $k) {
            $this->assertStringContainsString("SELECT '$k'", $sql);
        }
        $this->assertSame(22, count(array_unique(array_merge(array_column($m, 1), ['header_logo', 'footer_logo', 'seo_default_share_image', 'social_links']))));
        $this->assertSame(['enabled' => false], array_intersect_key($audit['home_launch_offer'], ['enabled' => 1]));

        // safety: never overwrites, never deletes, never touches existing rows or site_settings
        $code = preg_replace('/^--.*$/m', '', $sql);
        $this->assertSame(substr_count($code, 'INSERT INTO'), substr_count($code, 'ON DUPLICATE KEY UPDATE `key` = `key`'));
        $this->assertDoesNotMatchRegularExpression('/(DELETE|DROP|TRUNCATE|UPDATE\s+`?config_data|UPDATE\s+site_settings|INSERT\s+INTO\s+site_settings)/i', preg_replace('/ON DUPLICATE KEY UPDATE/', '', $code));
        $this->assertStringContainsString("NOT LIKE '%REPLACE_ME%'", $sql, 'unreplaced image placeholders are never inserted');
        $this->assertStringNotContainsString('https://res.cloudinary.com/crgeslfr', $sql, 'no invented real-looking image URL');
        $this->assertStringContainsString("setting_key = 'social_facebook'", $sql);
        $this->assertStringContainsString('modified_by', $sql);
    }
}
