<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Mcp\Support\McpRole;
use App\Models\CompanyEvent;
use App\Models\User;
use App\Services\Events\CompanyEventWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * POST /mcp/uploads/event-cover/{token}: an event's cover photo, sent to the one-time address the
 * event_cover_upload_link tool gave Claude (CompanyEventWriter::coverUploadUrl). It is how a photo the person
 * attached in the Claude app reaches FH: Claude's code-execution sandbox holds the file and sends it here, since a
 * connector tool only ever receives text.
 *
 * The address is the permission, so it is held tight: a random token, good once, for one event, for fifteen
 * minutes; the person it was made for must still be able to edit the event; the file is checked and re-encoded
 * exactly like a dashboard upload, and replaces the event's photo (one per event).
 */
class EventCoverUploadController extends Controller
{
    public function __invoke(Request $request, string $token, CompanyEventWriter $writer): JsonResponse
    {
        $grant = $writer->takeUploadToken($token);
        if ($grant === null) {
            return response()->json(['message' => 'This upload address has expired or was already used. Ask Claude for a new one.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'photo' => 'required|file|mimes:jpeg,jpg,png,webp|max:15360',
        ], [
            'photo.required' => 'Send the photo as the multipart field "photo".',
            'photo.max' => 'The photo must be 15MB or smaller.',
            'photo.mimes' => 'The photo must be a JPG, PNG or WebP image.',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first().' Ask Claude for a new upload address and try again.'], 422);
        }

        $user = User::query()->find($grant['user_id']);
        $event = CompanyEvent::live()->find($grant['event_id']);
        $role = $user instanceof User ? McpRole::of($user) : null;

        // Checked again now, not only when the address was made: an agent switched off, or no longer the event's
        // owner, cannot use an address made earlier.
        // And the event has to be hidden still: a photo on a public event is a change people see, made on the website.
        if ($event === null || $role === null || $event->is_public || ($role !== McpRole::Admin && (int) $event->created_by !== (int) $user->id)) {
            return response()->json(['message' => 'This upload address is no longer valid for that event.'], 403);
        }

        try {
            $photo = $writer->coverFromUpload($event, $request->file('photo'), $user->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'saved' => true,
            'event_id' => $event->id,
            'cover_photo' => $photo->image_url,
            'message' => 'The cover photo is saved. It replaced the event\'s previous photo, if it had one.',
        ], 201);
    }
}
