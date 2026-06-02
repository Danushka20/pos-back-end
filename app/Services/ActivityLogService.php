<?php

namespace App\Services;

use App\Interfaces\ActivityLogRepositoryInterface;
use Illuminate\Support\Facades\Auth;

class ActivityLogService
{
    public function __construct(private ActivityLogRepositoryInterface $activityLogRepository)
    {
    }

    /**
     * Log user login.
     */
    public function logLogin(int $userId): void
    {
        $this->activityLogRepository->create([
            'user_id' => $userId,
            'action' => 'login',
            'description' => 'User logged in',
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Log user logout.
     */
    public function logLogout(int $userId): void
    {
        $this->activityLogRepository->create([
            'user_id' => $userId,
            'action' => 'logout',
            'description' => 'User logged out',
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Log user registration.
     */
    public function logRegistration(int $userId, array $data): void
    {
        $this->activityLogRepository->create([
            'user_id' => $userId,
            'action' => 'register',
            'model_type' => 'User',
            'model_id' => $userId,
            'description' => 'User registered',
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Log user creation by admin.
     */
    public function logUserCreation(int $createdUserId, array $userData): void
    {
        $this->activityLogRepository->create([
            'user_id' => Auth::id(),
            'action' => 'create',
            'model_type' => 'User',
            'model_id' => $createdUserId,
            'description' => 'Created user: ' . $userData['name'],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Log user update.
     */
    public function logUserUpdate(int $userId, array $oldData, array $newData): void
    {
        $changes = [];
        foreach ($newData as $key => $value) {
            if (isset($oldData[$key]) && $oldData[$key] !== $value) {
                $changes[$key] = [
                    'old' => $oldData[$key],
                    'new' => $value,
                ];
            }
        }

        $this->activityLogRepository->create([
            'user_id' => Auth::id(),
            'action' => 'update',
            'model_type' => 'User',
            'model_id' => $userId,
            'description' => 'Updated user profile',
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'changes' => $changes,
        ]);
    }

    /**
     * Log user deletion.
     */
    public function logUserDeletion(int $userId, string $userName): void
    {
        $this->activityLogRepository->create([
            'user_id' => Auth::id(),
            'action' => 'delete',
            'model_type' => 'User',
            'model_id' => $userId,
            'description' => 'Deleted user: ' . $userName,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Log password change.
     */
    public function logPasswordChange(int $userId): void
    {
        $this->activityLogRepository->create([
            'user_id' => $userId,
            'action' => 'change_password',
            'description' => 'Password changed',
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Log password reset.
     */
    public function logPasswordReset(int $userId, int $resetById): void
    {
        $this->activityLogRepository->create([
            'user_id' => $resetById,
            'action' => 'reset_password',
            'model_type' => 'User',
            'model_id' => $userId,
            'description' => 'Password reset performed',
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Log generic action.
     */
    public function log(string $action, ?int $userId = null, ?string $modelType = null, ?int $modelId = null, ?string $description = null, ?array $changes = null): void
    {
        $this->activityLogRepository->create([
            'user_id' => $userId ?? Auth::id(),
            'action' => $action,
            'model_type' => $modelType,
            'model_id' => $modelId,
            'description' => $description,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'changes' => $changes,
        ]);
    }
}
