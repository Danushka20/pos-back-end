<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\UserService;
use App\Services\ActivityLogService;
use App\Services\SubscriptionService;
use App\Services\PermissionService;
use App\Services\CompanySettingService;
use App\Support\UserSchema;
use App\Models\Company;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function __construct(
        private UserService $userService,
        private ActivityLogService $activityLogService,
        private SubscriptionService $subscriptionService,
        private PermissionService $permissionService,
        private CompanySettingService $companySettingService,
    ) {
    }

    /**
     * Register a new user
     */
    public function register(Request $request)
    {
        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'email' => 'required|email|unique:users',
                'password' => 'required|string|min:8|confirmed',
                'phone' => 'nullable|string|max:20',
                'city' => 'nullable|string|max:255',
            ]);

            $user = $this->userService->register($validated);
            $this->activityLogService->logRegistration($user->id, $validated);

            return response()->json([
                'success' => true,
                'message' => 'User registered successfully',
                'data' => $user,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Login user
     */
    public function login(Request $request)
    {
        try {
            $validated = $request->validate([
                'email' => 'required|email',
                'password' => 'required|string',
            ]);

            $user = $this->userService->login($validated['email'], $validated['password']);

            try {
                $this->activityLogService->logLogin($user->id);
            } catch (\Throwable) {
                // activity_logs table may be missing on older installs
            }

            $token = $user->createToken('POS-APP')->plainTextToken;

            $user->load('roleModel');

            $company = null;
            $subscription = null;
            try {
                $subscription = $this->subscriptionService->getStatusForUser($user);
            } catch (\Throwable) {
                // subscription tables may be missing on older DBs
            }
            if (UserSchema::hasCompanyIdColumn()) {
                try {
                    $company = $this->companySettingService->getCompanyForUser($user);
                } catch (\Throwable) {
                    // company provisioning failed
                }
            } else {
                $company = Company::where('user_id', $user->id)->first();
            }

            $formattedUser = null;
            try {
                $formattedUser = $this->permissionService->formatUserForApi($user);
            } catch (\Throwable) {
                // still return token if profile formatting fails on older DBs
            }

            return response()->json([
                'success' => true,
                'message' => 'Login successful',
                'data' => [
                    'user' => $formattedUser,
                    'company' => $company
                        ? $this->companySettingService->formatCompany($company)
                        : null,
                    'token' => $token,
                    'subscription' => $subscription,
                ],
            ], 200);
        } catch (QueryException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Database schema is out of date. On the server run: php artisan migrate --force',
            ], 500);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 401);
        }
    }

    /**
     * Logout user
     */
    public function logout(Request $request)
    {
        try {
            $userId = $request->user()->id;
            $this->activityLogService->logLogout($userId);
            
            $request->user()->currentAccessToken()->delete();

            return response()->json([
                'success' => true,
                'message' => 'Logout successful',
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Get current user profile
     */
    public function profile(Request $request)
    {
        $user = $request->user();
        $user->load('roleModel');

        return response()->json([
            'success' => true,
            'data' => $this->permissionService->formatUserForApi($user),
        ], 200);
    }

    /**
     * Change password
     */
    public function changePassword(Request $request)
    {
        try {
            $validated = $request->validate([
                'old_password' => 'required|string',
                'new_password' => 'required|string|min:8|confirmed',
            ]);

            $this->userService->changePassword(
                $request->user()->id,
                $validated['old_password'],
                $validated['new_password']
            );

            return response()->json([
                'success' => true,
                'message' => 'Password changed successfully',
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }
}
