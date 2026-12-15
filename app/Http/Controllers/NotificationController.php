<?php

namespace App\Http\Controllers;

use App\Helpers\FirebaseService;
use App\Helpers\TranslationHelper;
use App\Helpers\UserHelper;
use App\Models\Forwarder;
use App\Notifications\PatientCounterReferral;
use App\Notifications\PatientReferralAssignment;
use Illuminate\Http\Request;
use App\Notifications\PatientReferral;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NotificationController extends Controller
{
    // The push to the admins about a new referral (`sendReferralPush`)
    const REFERRAL_PUSH_EVENT = 'patient_referral';
    const REFERRAL_PUSH_TITLE_KEY = 'referral.notification.title';
    const REFERRAL_PUSH_BODY_KEY = 'referral.notification.body';

    public function patientReferral(Request $request)
    {
        $request->validate([
            'clinic_id' => 'required|exists:clinics,id',
            'region_id' => 'required|exists:regions,id',
            'phc_worker_id' => 'required|integer',
        ]);

        $clinicId = $request->integer('clinic_id');
        $regionId = $request->integer('region_id');

        // Fetch healthcare worker information.
        $healthcareWorker = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-id', [
            'id' => $request->integer('phc_worker_id'),
        ]);

        if ($healthcareWorker->successful()) {

            User::where('clinic_id', $clinicId)
                ->where('region_id', $regionId)
                ->where('notifiable', 1)
                ->where('enabled', 1)
                ->get()
                ->map(function (User $user) use ($healthcareWorker) {
                    $user->notify(new PatientReferral($user, $healthcareWorker));

                    // Not to fail the referral when it fails
                    try {
                        $this->sendReferralPush($user, $healthcareWorker->json());
                    } catch (\Exception $e) {
                        Log::error('Referral push failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                    }
                });
        }
    }

    public function patientReferralAssignment(Request $request)
    {
        $request->validate([
            'clinic_id' => 'required|exists:clinics,id',
            'therapist_id' => 'required|integer',
            'status' => 'required|string|in:accepted,declined',
        ]);

        $clinicId = $request->integer('clinic_id');
        $therapistId = $request->integer('therapist_id');
        $status = $request->input('status');

        $accessToken = Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE);

        $therapist = Http::withToken($accessToken)->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-id', [
            'id' => $therapistId,
        ]);

        if ($therapist->successful()) {
            User::where('clinic_id', $clinicId)
                ->where('notifiable', 1)
                ->get()
                ->map(function (User $user) use ($therapist, $status) {
                    $user->notify(new PatientReferralAssignment($user, $therapist, $status));
                });
        }
    }

    public function patientCounterReferral(Request $request)
    {
        $request->validate([
            'phc_service_id' => 'required|exists:phc_services,id',
            'therapist_id' => 'required|integer',
        ]);

        $phcServiceId = $request->integer('phc_service_id');
        $therapistId = $request->integer('therapist_id');

        $accessToken = Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE);

        $therapist = Http::withToken($accessToken)->get(env('THERAPIST_SERVICE_URL') . '/therapist/by-id', [
            'id' => $therapistId,
        ]);

        if ($therapist->successful()) {
            User::where('phc_service_id', $phcServiceId)
                ->where('notifiable', 1)
                ->get()
                ->map(function (User $user) use ($therapist) {
                    $user->notify(new PatientCounterReferral($user, $therapist));
                });
        }
    }

    /**
     * Push to the admin's browsers (the admin web app, which reloads its referrals), besides the email. The text falls
     * back to English until its translations are added.
     *
     * @param \App\Models\User $user
     * @param array $healthcareWorker Who referred the patient
     *
     * @return void
     */
    private function sendReferralPush(User $user, array $healthcareWorker): void
    {
        $tokens = $user->devices->pluck('fcm_token')->filter();

        if ($tokens->isEmpty()) {
            return;
        }

        $translations = TranslationHelper::getTranslations($user->language_id);
        $sender = UserHelper::getFullName($healthcareWorker['last_name'], $healthcareWorker['first_name'], $user->language_id);
        $title = ($translations[self::REFERRAL_PUSH_TITLE_KEY] ?? '') ?: 'New patient referral';
        $body = str_replace('${sender_name}', $sender, ($translations[self::REFERRAL_PUSH_BODY_KEY] ?? '') ?: '${sender_name} referred a patient to your clinic');

        foreach ($tokens as $token) {
            FirebaseService::send([
                'token' => $token,
                'notification' => ['title' => $title, 'body' => $body],
                'data' => ['event_type' => self::REFERRAL_PUSH_EVENT],
            ]);
        }
    }
}
