<?php

namespace Tests\Feature;

use App\Models\Magazine;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAuthTables;
use Tests\TestCase;

/**
 * A magazine's city (magazines.city_id, a row of cities): saved with the issue, returned with it by name,
 * and matched by the list's search alongside the title and the description. And its publish year
 * (magazines.publish_year, which was a full date): what the list is ordered and filtered by.
 */
class MagazineTest extends TestCase
{
    use CreatesAuthTables;

    private const BUTUAN = 11;

    private const BACOLOD = 12;

    private const DAVAO = 13;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAuthTables();
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin']]);

        Schema::create('provinces', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('cities', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('province_id');
            $table->timestamps();
        });
        Schema::create('magazines', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('slug')->unique();
            $table->json('cover_photo')->nullable();
            $table->string('description')->nullable();
            $table->unsignedBigInteger('city_id')->nullable();
            $table->json('pdf_file')->nullable();
            $table->unsignedSmallInteger('publish_year')->nullable();
            $table->timestamps();
        });

        DB::table('provinces')->insert([
            ['id' => 1, 'name' => 'Agusan del Norte'],
            ['id' => 2, 'name' => 'Negros Occidental'],
            ['id' => 3, 'name' => 'Davao del Sur'],
        ]);
        DB::table('cities')->insert([
            ['id' => self::BUTUAN, 'name' => 'Butuan City', 'province_id' => 1],
            ['id' => self::BACOLOD, 'name' => 'Bacolod City', 'province_id' => 2],
            ['id' => self::DAVAO, 'name' => 'Davao City', 'province_id' => 3],
        ]);
    }

    private function admin(): User
    {
        return User::forceCreate([
            'name' => 'Admin User',
            'email' => uniqid('admin', true).'@example.com',
            'password' => 'secret',
            'role_id' => 1,
        ]);
    }

    private function magazine(string $title, ?int $cityId, int $year = 2026): Magazine
    {
        return Magazine::create([
            'title' => $title,
            'city_id' => $cityId,
            'publish_year' => $year,
        ]);
    }

    public function test_the_list_is_newest_year_first_and_can_be_kept_to_one_year(): void
    {
        $this->magazine('Older Issue', null, 2024);
        $this->magazine('First of 2026', null, 2026);
        $this->magazine('An Issue of 2025', null, 2025);
        $this->magazine('Second of 2026', null, 2026);

        $this->getJson('/api/magazines')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Second of 2026')
            ->assertJsonPath('data.0.publish_year', 2026)
            ->assertJsonPath('data.1.title', 'First of 2026')
            ->assertJsonPath('data.2.title', 'An Issue of 2025')
            ->assertJsonPath('data.3.title', 'Older Issue');

        $this->getJson('/api/magazines?year=2025')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'An Issue of 2025');

        $this->getJson('/api/magazines/years')->assertOk()->assertExactJson([2026, 2025, 2024]);
    }

    public function test_a_magazine_needs_a_publish_year_that_is_a_year(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/magazines', ['title' => 'No Year'])
            ->assertStatus(422)->assertJsonValidationErrors('publish_year');
        $this->postJson('/api/magazines', ['title' => 'A Date, Not a Year', 'publish_year' => '2026-05-01'])
            ->assertStatus(422)->assertJsonValidationErrors('publish_year');

        $magazine = $this->magazine('Making History', null, 2025);
        $this->putJson("/api/magazines/{$magazine->id}", ['publish_year' => 2024])
            ->assertOk()
            ->assertJsonPath('data.publish_year', 2024);
    }

    public function test_the_search_finds_a_magazine_by_its_city_or_the_citys_province(): void
    {
        $this->magazine('Making History', self::BUTUAN);
        $this->magazine('The Sweet Spot of Property Growth', self::BACOLOD);
        $this->magazine('Global Partners', null);

        $this->getJson('/api/magazines?search=butuan')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Making History')
            ->assertJsonPath('data.0.city_id', self::BUTUAN)
            ->assertJsonPath('data.0.city.name', 'Butuan City')
            ->assertJsonPath('data.0.city.label', 'Butuan City, Agusan del Norte');

        $this->getJson('/api/magazines?search=negros')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.city_id', self::BACOLOD);

        // The title still matches, and an issue without a city says so.
        $this->getJson('/api/magazines?search=global')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.city_id', null)
            ->assertJsonPath('data.0.city', null);
    }

    public function test_the_list_can_be_kept_to_one_city_and_the_filter_offers_only_cities_with_issues(): void
    {
        $this->magazine('Bacolod Rising', self::BACOLOD, 2025);
        $this->magazine('Bacolod City, a Super City in the Making', self::BACOLOD, 2024);
        $this->magazine('The Butuan Advantage', self::BUTUAN, 2025);
        $this->magazine('Global Partners', null, 2025);

        $this->getJson('/api/magazines?city_id='.self::BACOLOD)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.title', 'Bacolod Rising');

        // Together with the year.
        $this->getJson('/api/magazines?year=2024&city_id='.self::BACOLOD)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Bacolod City, a Super City in the Making');

        // Davao has no issue, so it is not offered.
        $this->getJson('/api/magazines/cities')
            ->assertOk()
            ->assertExactJson([
                ['id' => self::BACOLOD, 'name' => 'Bacolod City', 'province' => 'Negros Occidental', 'label' => 'Bacolod City, Negros Occidental', 'issues' => 2],
                ['id' => self::BUTUAN, 'name' => 'Butuan City', 'province' => 'Agusan del Norte', 'label' => 'Butuan City, Agusan del Norte', 'issues' => 1],
            ]);
    }

    public function test_a_magazine_is_saved_with_its_city_and_shown_with_it(): void
    {
        Sanctum::actingAs($this->admin());

        $slug = $this->postJson('/api/magazines', [
            'title' => 'Why Davao Is Built for the Long Cycle',
            'city_id' => self::DAVAO,
            'publish_year' => 2026,
        ])->assertCreated()
            ->assertJsonPath('data.city_id', self::DAVAO)
            ->assertJsonPath('data.city.label', 'Davao City, Davao del Sur')
            ->json('data.slug');

        $this->getJson("/api/magazines/{$slug}")
            ->assertOk()
            ->assertJsonPath('data.city.label', 'Davao City, Davao del Sur');
    }

    public function test_the_city_dropdown_lists_every_city_with_its_province_by_name(): void
    {
        $this->getJson('/api/cities')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0', ['id' => self::BACOLOD, 'name' => 'Bacolod City', 'province' => 'Negros Occidental', 'label' => 'Bacolod City, Negros Occidental'])
            ->assertJsonPath('data.1.label', 'Butuan City, Agusan del Norte')
            ->assertJsonPath('data.2.label', 'Davao City, Davao del Sur');
    }

    public function test_a_city_that_is_not_one_of_the_sites_cities_is_refused(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/magazines', [
            'title' => 'Nowhere',
            'city_id' => 999,
            'publish_year' => 2026,
        ])->assertStatus(422)->assertJsonValidationErrors('city_id');
    }

    public function test_an_edit_changes_or_clears_the_city_and_leaves_it_alone_when_not_sent(): void
    {
        Sanctum::actingAs($this->admin());
        $magazine = $this->magazine('The Butuan Advantage', self::BUTUAN);

        $this->putJson("/api/magazines/{$magazine->id}", ['title' => 'The Butuan Advantage, Revisited'])
            ->assertOk()
            ->assertJsonPath('data.city_id', self::BUTUAN);

        $this->putJson("/api/magazines/{$magazine->id}", ['city_id' => self::DAVAO])
            ->assertOk()
            ->assertJsonPath('data.city.label', 'Davao City, Davao del Sur');

        $this->putJson("/api/magazines/{$magazine->id}", ['city_id' => null])
            ->assertOk()
            ->assertJsonPath('data.city_id', null)
            ->assertJsonPath('data.city', null);
    }
}
