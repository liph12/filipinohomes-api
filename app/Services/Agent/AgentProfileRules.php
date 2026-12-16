<?php

namespace App\Services\Agent;

/** The profile fields an agent's page holds, validated one way for the agent's own save and the admin's Configure panel. */
final class AgentProfileRules
{
    /**
     * @param  bool  $required  true for the agent's own save (names and phone must be there); false for a partial admin edit
     * @return array<string, string>
     */
    public static function rules(bool $required = true): array
    {
        $must = $required ? 'required' : 'sometimes|required';

        return [
            'first_name' => $must.'|string|max:255',
            'middle_name' => 'nullable|string|max:255',
            'last_name' => $must.'|string|max:255',
            'suffix' => 'nullable|string|max:20',
            'mobile_no' => $must.'|string|max:20',
            'whats_app_no' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:500',
            'socials' => 'nullable|array',
            'socials.facebook' => 'nullable|string|max:255',
            'socials.instagram' => 'nullable|string|max:255',
            'socials.twitter' => 'nullable|string|max:255',
            'socials.linkedin' => 'nullable|string|max:255',
            'socials.youtube' => 'nullable|string|max:255',
            'socials.tiktok' => 'nullable|string|max:255',
            'bio' => 'nullable|string',
            'avatar' => 'nullable|string|url',
            'geo_location' => 'nullable|array:lat,lng',
            'birthdate' => 'nullable|date',
            'gender' => 'nullable|string|in:male,female',
        ];
    }
}
