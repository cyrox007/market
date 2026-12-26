<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use App\Support\PhoneNumber;

class ContactResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $phone=$this->resource->primaryContact('phones');
        return [
            'home_meta_title' => $this->home_meta_title,
            'company_name' => $this->company_name,
            'address' => $this->address,
            'phones' => $this->publicRows($this->phones??[],['phone','label','purpose','is_primary']),
            'emails' => $this->publicRows($this->emails??[],['email','label','purpose','is_primary']),
            'social_networks' => $this->publicRows($this->social_networks??[],['name','url']),
            'map_embed' => $this->map_embed,
            'working_hours' => $this->publicRows($this->working_hours??[],['day','hours']),
            'organization' => $this->resource->publicOrganization(),
            'primary_phone' => $phone,
            'primary_phone_e164' => $phone!==null?PhoneNumber::normalize($phone):null,
            'primary_email' => $this->resource->primaryContact('emails'),
            'phones_configured' => $this->phones !== null,
            'emails_configured' => $this->emails !== null,
            'working_hours_configured' => $this->working_hours !== null,
        ];
    }

    private function publicRows(mixed $rows,array $keys): array
    {
        if (!is_array($rows)) { return []; }
        $result=[];
        foreach ($rows as $row) {
            if (is_string($row)) { $result[]=$row; }
            elseif (is_array($row)) {
                $result[]=array_filter(Arr::only($row,$keys),fn($value)=>is_string($value)||is_bool($value)||$value===null);
            }
        }
        return $result;
    }
}


