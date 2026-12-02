<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A prepared listing can start from a seller's lead (a brief sent through a Buyers & Sellers Link): the server copies
// what the listing needs out of the lead into the prepared listing, so the AI never receives it, and the lead is
// marked as listed when the agent creates the listing (docs/mcp.md, "Prepared listings").
//
// client_brief_id says which lead. It is a plain number, not a foreign key: a lead that is deleted must not take a
// prepared listing (or its audit row) with it, and a prepared listing is only ever read for that one number.
//
// One OPEN prepared listing per lead is not an index: a partial unique index is not portable to MySQL, and "open"
// is a status AND an end date. DraftWriter holds the rule, under the same lock that holds a person's other limits.
//
// Everything that reads or writes the column asks whether it is there first, so the code can be deployed before this
// has run: until then a lead cannot be named in a save, and nothing else changes.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listing_drafts', function (Blueprint $table) {
            $table->unsignedBigInteger('client_brief_id')->nullable()->after('agent_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('listing_drafts', function (Blueprint $table) {
            $table->dropIndex(['client_brief_id']);
            $table->dropColumn('client_brief_id');
        });
    }
};
