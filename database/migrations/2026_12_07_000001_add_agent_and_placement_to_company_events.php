<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Company events learn whose they are, and where they appear.
 *
 *  - `agent_id` is the agent an event belongs to; null is a company event (made by an admin), which is always on the
 *    Filipino Homes events page. It is a plain indexed column, deliberately not a foreign key: agents are soft-deleted, and
 *    a "null on delete" would quietly turn an agent's events into company events. An agent that is deleted or not active
 *    keeps its events, which are then not shown anywhere until the agent is back (AgentEventPlacement::effective()).
 *  - `placement` is where an agent's event is meant to appear: `own_page` (the agent's own page only), `events_page` (the
 *    Filipino Homes events page only) or `both`. Null for a company event. One column, not two flags, so there is no way
 *    to say "nowhere", and the value is one-to-one with what the person picks. Whether the choice counts is the site-wide
 *    setting `events.agent_placement` (read when a page is read, never written into the rows), so the stored value is kept
 *    when the setting changes and comes back when it is changed again.
 *
 * Events that agents already made (agent events shipped on 2026-12-02, so there are few) are backfilled as agent events with
 * `both`, which is what they were: listed on the events page (the creator's agents row that is not deleted, when there are two). Under the default setting (`own_page`) they then appear on
 * their agent's own page only, and an agent without a page has them not shown anywhere until they make one. Count them
 * first (see the deploy notes in docs/mcp.md). The backfill uses the query builder, not the models, so it does not depend on
 * code that changes later.
 *
 * Run it by hand on api2 before the code: the public events list filters on these columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_events', function (Blueprint $table) {
            $table->unsignedBigInteger('agent_id')->nullable()->after('created_by');
            $table->string('placement', 16)->nullable()->after('agent_id');
            $table->index('agent_id', 'company_events_agent_idx');
        });

        // An agent's event is one whose creator has the agent role and an agents row. A user can have more than one row (a deleted
        // profile and a new one): the one that is not deleted wins, else the lowest id, so an event of an active creator is never
        // pointed at a deleted profile (which would show it nowhere). Aggregates only, so MySQL's ONLY_FULL_GROUP_BY is satisfied.
        $made = DB::table('company_events as e')
            ->join('users as u', 'u.id', '=', 'e.created_by')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->join('agents as a', 'a.user_id', '=', 'u.id')
            ->where('r.name', 'agent')
            ->whereNull('e.agent_id')
            ->groupBy('e.id')
            ->select('e.id as event_id', DB::raw('COALESCE(MIN(CASE WHEN a.deleted_at IS NULL THEN a.id END), MIN(a.id)) as agent_id'))
            ->get();

        foreach ($made as $row) {
            DB::table('company_events')->where('id', $row->event_id)->update(['agent_id' => $row->agent_id, 'placement' => 'both']);
        }
    }

    public function down(): void
    {
        Schema::table('company_events', function (Blueprint $table) {
            $table->dropIndex('company_events_agent_idx');
            $table->dropColumn(['agent_id', 'placement']);
        });
    }
};
