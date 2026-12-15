<?php

namespace App\Http\Controllers;

use App\Helpers\KeycloakHelper;
use App\Http\Resources\UserResource;
use App\Models\Device;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use OpenApi\Spec as OA;

class ProfileController extends Controller
{
    /**
     * @return \App\Http\Resources\UserResource
     */
    #[OA\Operation\Get(
        path: '/api/user/profile',
        tags: ['User profile'],
        summary: 'Get user profile',
        operationId: 'getUserProfile',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getUserProfile()
    {
        $user = User::findOrFail(Auth::id());
        $data = ['last_login' => KeycloakHelper::getAuthTime()];
        // Update enabled to true when first login.
        if (!$user->last_login) {
            $data['enabled'] = true;
        }
        $user->update($data);

        return new UserResource($user);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|bool[]
     */
    #[OA\Operation\Put(
        path: '/api/user/update-password',
        tags: ['User profile'],
        summary: 'Update user password',
        operationId: 'updateUserPassword',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'current_password',
                in: 'query',
                description: 'Current password',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'new_password',
                in: 'query',
                description: 'New password',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function updatePassword(Request $request)
    {
        $user = Auth::user();
        $password = $request->input('current_password');
        $userResponse = KeycloakHelper::getLoginUser($user->email, $password);
        if ($userResponse->successful()) {
            // TODO: use own user token.
            $token = KeycloakHelper::getKeycloakAccessToken();
            $userUrl = KeycloakHelper::getUserUrl() . '/' .  KeycloakHelper::getUserUuid();
            $newPassword = $request->input('new_password');
            $isCanSetPassword = KeycloakHelper::resetUserPassword(
                $token,
                $userUrl,
                $newPassword,
                false
            );

            if ($isCanSetPassword) {
                return ['success' => true];
            }

            return ['success' => false, 'message' => 'error_message.cannot_change_password'];
        }

        return ['success' => false, 'message' => 'error_message.wrong_password'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/user/update-information',
        tags: ['User profile'],
        summary: 'Update user profile',
        operationId: 'updateUserProfile',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'first_name',
                in: 'query',
                description: 'First name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'last_name',
                in: 'query',
                description: 'Last name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'gender',
                in: 'query',
                description: 'gender',
                required: true,
                schema: new OA\Schema(type: 'string', enum: ['male', 'female', 'other']),
            ),
            new OA\Parameter(
                name: 'language_id',
                in: 'query',
                description: 'Language id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'language_code',
                in: 'query',
                description: 'Language code',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function updateUserProfile(Request $request)
    {
        try {
            DB::transaction(function () use ($request) {
                $data = $request->all();

                $user = User::findOrFail(Auth::id());

                $user->update([
                    'first_name'  => $data['first_name'],
                    'last_name'   => $data['last_name'],
                    'gender'      => $data['gender'],
                    'language_id' => $data['language_id'],
                    'notifiable'  => $data['notifiable'],
                ]);

                KeycloakHelper::syncUserProfile($user, $data['language_code'] ?? null);
            });
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        return ['success' => true, 'message' => 'success_message.profile_update'];
    }

    /**
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/user/update-last-access',
        tags: ['User profile'],
        summary: 'Update user last access',
        operationId: 'updateUserLastAccess',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function updateLastAccess()
    {
        try {
            $user = User::findOrFail(Auth::id());
            $user->update([
                'last_login' => KeycloakHelper::getAuthTime(),
                'enabled' => true,
            ]);
            return ['success' => true, 'message' => 'Successful'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Saves the token of the browser the user is in (the admin web app), which pushes are sent to.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function createFirebaseToken(Request $request)
    {
        $validated = $request->validate([
            'firebase_token' => 'required|string|max:255',
            'device_id' => 'required|string|max:255',
        ]);
        $userId = Auth::id();

        Device::updateOrCreate(
            ['device_id' => $validated['device_id']],
            ['user_id' => $userId, 'fcm_token' => $validated['firebase_token']],
        );

        // The browser's earlier user stops getting its pushes
        Device::whereNot('user_id', $userId)
            ->where('fcm_token', $validated['firebase_token'])
            ->delete();

        return response()->json(['success' => true]);
    }
}
