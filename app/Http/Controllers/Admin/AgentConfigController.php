<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\Agent\AgentConfigService;
use App\Services\Agent\AgentMerger;
use App\Services\Agent\AgentProfileRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The Configure panel on the admin Agents page: one agent's profile, sign-in, region, listings, inquiries, access, and
 * merging a second account of the same person into this one. Admin only (the route group). Every change is a method of
 * AgentConfigService / AgentMerger and leaves a System Logs row (source "admin_agent_config").
 */
class AgentConfigController extends Controller
{
    public function __construct(private readonly AgentConfigService $config, private readonly AgentMerger $merger) {}

    /** GET /admin/agents/{agent}/config */
    public function show(Agent $agent): JsonResponse
    {
        return response()->json(['data' => $this->config->overview($agent)]);
    }

    /** PATCH /admin/agents/{agent}/config/profile */
    public function profile(Request $request, Agent $agent): JsonResponse
    {
        $data = $request->validate(AgentProfileRules::rules(false));

        return response()->json($this->config->updateProfile($request->user(), $agent, $data) + ['data' => $this->config->overview($agent->refresh())]);
    }

    /** PATCH /admin/agents/{agent}/config/email  {email, sign_out?} */
    public function email(Request $request, Agent $agent): JsonResponse
    {
        $v = $request->validate(['email' => 'required|string|email|max:191', 'sign_out' => 'sometimes|boolean']);
        $old = $this->config->changeEmail($request->user(), $agent, $v['email'], (bool) ($v['sign_out'] ?? false));

        return response()->json(['old_email' => $old, 'data' => $this->config->overview($agent->refresh())]);
    }

    /** PATCH /admin/agents/{agent}/config/lr-email  {lr_email: string|null, confirm?} */
    public function lrEmail(Request $request, Agent $agent): JsonResponse
    {
        $v = $request->validate(['lr_email' => 'nullable|string|email|max:191', 'confirm' => 'sometimes|boolean']);
        $answer = $this->config->setLrEmail($request->user(), $agent, $v['lr_email'] ?? null, (bool) ($v['confirm'] ?? false));

        return response()->json($answer + ['data' => $this->config->overview($agent->refresh())]);
    }

    /** PATCH /admin/agents/{agent}/config/region  {region: string|null} */
    public function region(Request $request, Agent $agent): JsonResponse
    {
        $v = $request->validate(['region' => 'present|nullable|string|max:40']);
        $this->config->setRegion($request->user(), $agent, $v['region']);

        return response()->json(['data' => $this->config->overview($agent->refresh())]);
    }

    /** GET /admin/agents/{agent}/config/transfer  what a transfer would move */
    public function transferPreview(Agent $agent): JsonResponse
    {
        return response()->json(['listings' => $this->config->listingsPreview($agent), 'open_inquiries' => $this->config->openInquiryCount((int) $agent->user_id)]);
    }

    /** POST /admin/agents/{agent}/config/transfer-listings  {to_agent_id} */
    public function transferListings(Request $request, Agent $agent): JsonResponse
    {
        $to = Agent::withTrashed()->with('user')->findOrFail($request->validate(['to_agent_id' => 'required|integer|exists:agents,id'])['to_agent_id']);

        return response()->json(['moved' => $this->config->transferListings($request->user(), $agent, $to), 'data' => $this->config->overview($agent->refresh())]);
    }

    /** POST /admin/agents/{agent}/config/transfer-inquiries  {to_agent_id} */
    public function transferInquiries(Request $request, Agent $agent): JsonResponse
    {
        $to = Agent::withTrashed()->with('user')->findOrFail($request->validate(['to_agent_id' => 'required|integer|exists:agents,id'])['to_agent_id']);

        return response()->json(['moved' => $this->config->transferInquiries($request->user(), $agent, $to), 'data' => $this->config->overview($agent->refresh())]);
    }

    /** POST /admin/agents/{agent}/config/sign-out */
    public function signOut(Request $request, Agent $agent): JsonResponse
    {
        $this->config->signOutEverywhere($request->user(), $agent);

        return response()->json(['message' => 'Signed out of every device.']);
    }

    /** POST /admin/agents/{agent}/config/send-code */
    public function sendCode(Request $request, Agent $agent): JsonResponse
    {
        $this->config->sendSignInCode($request->user(), $agent);

        return response()->json(['message' => 'A sign-in code was emailed to the agent.']);
    }

    /**
     * GET /admin/agents/{agent}/config/merge-suggestions
     * Accounts that look like the same person: the same name, or the same mobile number. A short list for the picker's first view.
     */
    public function mergeSuggestions(Agent $agent): JsonResponse
    {
        $first = strtolower(trim(explode(' ', trim((string) $agent->first_name))[0] ?? ''));
        $last = strtolower(trim((string) $agent->last_name));
        $mobile = preg_replace('/\D+/', '', (string) $agent->mobile_no);

        $rows = Agent::query()->with('user:id,email')->where('id', '!=', $agent->id)
            ->where(function ($q) use ($first, $last, $mobile) {
                if ($first !== '' && $last !== '') {
                    $q->orWhere(fn ($n) => $n->whereRaw('LOWER(last_name) = ?', [$last])->whereRaw('LOWER(first_name) LIKE ?', [$first.'%']));
                }
                if (strlen($mobile) >= 9) {
                    $q->orWhere('mobile_no', 'like', '%'.substr($mobile, -9));
                }
                $q->orWhereRaw('1 = 0');
            })
            ->limit(8)->get();

        return response()->json(['data' => $rows->map(fn (Agent $a) => $this->candidate($a))->values()]);
    }

    /** GET /admin/agents/{agent}/config/merge-preview?from_agent_id= */
    public function mergePreview(Request $request, Agent $agent): JsonResponse
    {
        $from = $this->from($request);

        return response()->json(['data' => $this->merger->preview($agent, $from) + ['keep' => $this->candidate($agent), 'from' => $this->candidate($from)]]);
    }

    /** POST /admin/agents/{agent}/config/merge  {from_agent_id, sign_in_email: from|keep, fill_blanks?} */
    public function merge(Request $request, Agent $agent): JsonResponse
    {
        $v = $request->validate([
            'from_agent_id' => 'required|integer|exists:agents,id',
            'sign_in_email' => ['required', Rule::in(['from', 'keep'])],
            'fill_blanks' => 'sometimes|boolean',
        ]);
        $from = Agent::withTrashed()->with('user')->findOrFail($v['from_agent_id']);

        $result = $this->merger->merge($request->user(), $agent, $from, $v['sign_in_email'], (bool) ($v['fill_blanks'] ?? true));

        return response()->json(['data' => $result, 'agent' => $this->config->overview($agent->refresh())]);
    }

    private function from(Request $request): Agent
    {
        return Agent::withTrashed()->with('user')->findOrFail($request->validate(['from_agent_id' => 'required|integer|exists:agents,id'])['from_agent_id']);
    }

    /** @return array<string, mixed> */
    private function candidate(Agent $agent): array
    {
        $agent->loadMissing('user');
        $team = DB::table('team_agents as ta')->leftJoin('teams as t', 't.id', '=', 'ta.team_id')->where('ta.agent_id', $agent->id)->value('t.name');

        return [
            'agent_id' => (int) $agent->id,
            'user_id' => (int) $agent->user_id,
            'name' => trim($agent->first_name.' '.$agent->last_name) ?: $agent->user?->name,
            'email' => $agent->user?->email,
            'lr_email' => $agent->lr_email,
            'avatar' => is_array($agent->avatar) ? ($agent->avatar[0] ?? null) : $agent->avatar,
            'status' => $agent->status,
            'team' => $team,
            'listings' => (int) DB::table('listings')->where('agent_id', $agent->id)->whereNull('deleted_at')->count(),
            'last_online_at' => $agent->user?->last_online_at,
        ];
    }
}
