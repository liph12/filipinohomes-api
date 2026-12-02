<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mcp\Support\Capability;
use App\Models\McpCall;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin: what the AI may do beyond reading numbers (System Settings > AI access, "What the AI can do"). Admin role
 * only, see routes/api.php. One switch per capability (Off, Admins only, Everyone); the list says what each opens, so
 * the website needs no change when a capability gains a tool. A capability with no tool built on it yet is not listed
 * and cannot be set: a switch that opens nothing would be a lie on the page. What a capability is, and what its
 * switch does: docs/mcp.md, "What the AI can do".
 */
class McpCapabilityController extends Controller
{
    /** GET /admin/mcp-capabilities: each capability that has tools, its switch, and how much its tools were used. */
    public function index(): JsonResponse
    {
        return response()->json(['data' => array_map($this->row(...), Capability::shippedOnes())]);
    }

    /** PUT /admin/mcp-capabilities/{key}: set one switch to off, admins or on. */
    public function update(Request $request, string $key): JsonResponse
    {
        $capability = Capability::tryFrom($key);

        abort_unless($capability !== null && $capability->shipped(), 404);

        $data = $request->validate(['mode' => ['required', Rule::in(CapabilitySwitch::MODES)]]);

        CapabilitySwitch::set($capability, $data['mode'], $request->user());

        return response()->json(['data' => $this->row($capability)]);
    }

    /**
     * One capability as the page shows it.
     *
     * @return array<string, mixed>
     */
    private function row(Capability $capability): array
    {
        return [
            'key' => $capability->value,
            'title' => $capability->title(),
            'summary' => $capability->summary(),
            'mode' => CapabilitySwitch::mode($capability),
            'tools' => $capability->tools(),
            // What was asked of it and answered or refused: a call to a tool that was not offered (denied) is not use.
            'calls_7d' => McpCall::query()->whereIn('tool', $capability->tools())->where('outcome', '!=', 'denied')->where('created_at', '>=', now()->subDays(7))->count(),
        ];
    }
}
