<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TomatoPilotTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_retries_preserve_one_case_and_only_reviewed_reply_is_visible(): void
    {
        $tenant = Tenant::firstOrCreate(['id' => 1], ['name' => 'Tanzania', 'country_code' => 'tz']);
        $farmer = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $other = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $reviewer = User::factory()->create([
            'tenant_id' => $tenant->id, 'is_active' => true, 'is_verified_expert' => true,
        ]);
        config([
            'tomato_pilot.enabled' => true,
            'tomato_pilot.farmer_ids' => [$farmer->id, $other->id],
            'tomato_pilot.reviewer_ids' => [$reviewer->id],
        ]);
        $base = '/api/v1/tomato-pilot';
        $id = (string) Str::uuid();
        $photo = UploadedFile::fake()->image('test-tomato.png', 64, 64);
        $data = ['submission_id' => $id, 'symptoms' => 'Mfano: kuna madoa kwenye majani.', 'photo' => $photo];
        $this->postJson("$base/cases", $data)->assertUnauthorized();
        Sanctum::actingAs($farmer);
        $this->postJson("$base/cases", $data)->assertUnprocessable();
        $data['consent'] = true;
        $case = $this->postJson("$base/cases", $data)->assertCreated()
            ->assertJsonPath('data.status', 'awaiting_review')->assertJsonPath('data.reply_sw', null)
            ->json('data.id');
        $this->postJson("$base/cases", $data)->assertOk()->assertJsonPath('data.id', $case);
        $this->postJson("$base/cases", array_replace($data, ['symptoms' => 'Mfano mwingine.']))
            ->assertConflict();
        $this->assertDatabaseCount('tomato_pilot_cases', 1);
        $this->getJson("$base/review/$case/photo")->assertForbidden();
        Sanctum::actingAs($other);
        $this->getJson("$base/cases/$case")->assertNotFound();
        Sanctum::actingAs($reviewer);
        $this->getJson("$base/review/queue")->assertOk()->assertJsonPath('data.0.id', $case);
        $this->get("$base/review/$case/photo")->assertOk()->assertHeader('Content-Type', 'image/png');
        $reply = ['reply_sw' => 'Asante. Tafadhali ongeza picha inayoonyesha mmea mzima.'];
        $this->postJson("$base/review/$case", $reply)->assertOk()->assertJsonPath('data.status', 'reviewed');
        $this->postJson("$base/review/$case", $reply)->assertOk();
        $this->postJson("$base/review/$case", ['reply_sw' => 'Jibu tofauti.'])->assertConflict();
        $this->getJson("$base/review/queue")->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($farmer);
        $this->getJson("$base/cases/$case")->assertOk()->assertJsonPath('data.reply_sw', $reply['reply_sw']);
        config(['tomato_pilot.enabled' => false]);
        $this->getJson("$base/cases/$case")->assertNotFound();
    }
}
