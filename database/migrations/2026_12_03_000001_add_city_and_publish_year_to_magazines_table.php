<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Words a title uses for a city that are not the city's name in the cities table.
     * Both sides are written the way norm() leaves them.
     */
    private const ALIASES = [
        'gensan' => 'gen santos',
        'general santos' => 'gen santos',
        'cdo' => 'cagayan de oro',
    ];

    /**
     * Two changes to a magazine:
     *
     * 1. city_id: the city the issue is about (cities.id, a foreign key), so the list can be searched by
     *    city. Empty for an issue that is not about one city; emptied if the city is ever deleted.
     * 2. publish_year: the year it came out (2026), in place of publish_date. Each issue's year is taken
     *    from its date before the date is dropped; the month and the day are not kept.
     *
     * The issues already there get their city from their title, where the title names exactly one city.
     */
    public function up(): void
    {
        Schema::table('magazines', function (Blueprint $table) {
            $table->foreignId('city_id')->nullable()->after('description')->constrained('cities')->nullOnDelete();
            $table->unsignedSmallInteger('publish_year')->nullable()->after('publish_date');
            $table->index('publish_year');
        });

        DB::table('magazines')
            ->whereNotNull('publish_date')
            ->update(['publish_year' => DB::raw('YEAR(publish_date)')]);

        Schema::table('magazines', function (Blueprint $table) {
            $table->dropColumn('publish_date');
        });

        $cities = DB::table('cities')->get(['id', 'name']);
        foreach (DB::table('magazines')->get(['id', 'title']) as $magazine) {
            $cityId = $this->cityIdFor((string) $magazine->title, $cities);
            if ($cityId !== null) {
                DB::table('magazines')->where('id', $magazine->id)->update(['city_id' => $cityId]);
            }
        }
    }

    /** The date comes back as January 1 of the year: the month and the day were not kept. */
    public function down(): void
    {
        Schema::table('magazines', function (Blueprint $table) {
            $table->date('publish_date')->nullable()->after('publish_year');
        });

        DB::table('magazines')
            ->whereNotNull('publish_year')
            ->update(['publish_date' => DB::raw("CONCAT(publish_year, '-01-01')")]);

        Schema::table('magazines', function (Blueprint $table) {
            $table->dropIndex(['publish_year']);
            $table->dropColumn('publish_year');
            $table->dropConstrainedForeignId('city_id');
        });
    }

    /**
     * The one city a title names, or null.
     *
     * Only the rows named "… City" are looked for ("Davao City", by "Davao City" or just "Davao"): a
     * municipality's name is too often an ordinary word ("Real", "Bay", "Bago"). A title that names two
     * cities, or a name two cities share ("Naga City" in Cebu and in Camarines Sur), is left without one:
     * a person picks it in the form.
     *
     * @param  iterable<object{id: int, name: string}>  $cities
     */
    public function cityIdFor(string $title, iterable $cities): ?int
    {
        $haystack = ' '.$this->norm($title).' ';
        foreach (self::ALIASES as $alias => $name) {
            $haystack = str_replace(" {$alias} ", " {$name} ", $haystack);
        }

        $found = [];
        foreach ($cities as $city) {
            $name = $this->norm((string) $city->name);
            if (! str_ends_with($name, ' city')) {
                continue;
            }
            $base = substr($name, 0, -strlen(' city'));
            if ($base !== '' && str_contains($haystack, " {$base} ")) {
                $found[] = (int) $city->id;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /** Lower case, "Ilo-Ilo" as "iloilo", and everything that is not a letter or a digit as one space. */
    private function norm(string $text): string
    {
        $text = mb_strtolower($text);
        $text = str_replace('-', '', $text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '';

        return trim($text);
    }
};
