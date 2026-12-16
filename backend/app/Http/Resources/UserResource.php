<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'username' => $this->username,
            // The disk URL is absolute when APP_URL is set.
            'profile_photo' => $this->profile_photo ? url(Storage::disk('public')->url($this->profile_photo)) : null,
            'personal_information' => $this->personal_information,
            'professional_qualifications' => $this->professional_qualifications,
            'family_information' => $this->family_information,
            'role' => $this->role,
            'must_change_password' => (bool) $this->must_change_password,
            'two_factor_enabled_at' => $this->two_factor_confirmed_at,
            'created_at' => $this->created_at,
            'token' => $this->when(isset($this->token), $this->token),
            'registrations' => RegistrationResource::collection($this->whenLoaded('registrations')),
        ];
    }
}
