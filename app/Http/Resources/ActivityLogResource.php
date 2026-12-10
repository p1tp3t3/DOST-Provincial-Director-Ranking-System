<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// One activity log entry for the Activity Logs page: the row's summary, plus
// what its detail view shows (see ActivityLog for the details' shape). Where
// it was done from (IP address, device, page) is for the super admin only.
class ActivityLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user    = $this->user;
        $profile = $user?->profile;

        $firstName  = $profile?->first_name ?? '';
        $middleName = $profile?->middle_name ? $profile->middle_name . ' ' : '';
        $lastName   = $profile?->last_name ?? '';

        $seesOrigin = $request->user()?->role === 'super_admin';

        return [
            'id'              => $this->id,
            'employee_id'     => $user?->dost_employee_id,
            'email'           => $user?->email,
            'role'            => $user?->role,
            'name'            => trim($firstName . ' ' . $middleName . $lastName),
            'profile_picture' => $profile?->profile_picture,
            'province'        => $user?->province?->name,
            'region'          => $user?->region?->name ?? $user?->province?->region?->name,
            'type'            => $this->type,
            'description'     => $this->description,
            'details'         => $this->details,
            // Written before details were kept: only the summary is known.
            'summary_only'    => $this->details === null && $this->route === null && $this->ip_address === null,
            'created_at'      => $this->created_at,
            'origin'          => $seesOrigin ? [
                'ip_address' => $this->ip_address,
                'device'     => $this->device(),
                'route'      => $this->route,
            ] : null,
        ];
    }
}
