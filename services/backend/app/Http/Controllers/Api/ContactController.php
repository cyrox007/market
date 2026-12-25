<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ContactResource;
use App\Models\Settings\ContactSettings;
use App\Models\Settings\ContactSettingsReconciliationRequired;
use Illuminate\Http\JsonResponse;

class ContactController extends Controller
{
    public function show(): JsonResponse
    {
        try { $settings = ContactSettings::getInstance(); }
        catch (ContactSettingsReconciliationRequired) {
            return response()->json(['message'=>'Контактные данные временно недоступны.','code'=>'contact_settings_reconciliation_required'],503)->header('Cache-Control','no-store');
        }

        return response()->json([
            'contact' => new ContactResource($settings),
        ])->header('Cache-Control', 'no-store');
    }
}


