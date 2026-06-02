<?php

namespace App\Repositories;

use App\Interfaces\ActivityLogRepositoryInterface;
use App\Models\ActivityLog;
use Carbon\Carbon;

class ActivityLogRepository implements ActivityLogRepositoryInterface
{
    /**
     * Get all activity logs with pagination.
     */
    public function getAll(int $perPage = 15)
    {
        return ActivityLog::latest()->paginate($perPage);
    }

    /**
     * Get activity log by ID.
     */
    public function getById(int $id)
    {
        return ActivityLog::findOrFail($id);
    }

    /**
     * Create a new activity log.
     */
    public function create(array $data)
    {
        return ActivityLog::create($data);
    }

    /**
     * Get recent activity logs.
     */
    public function getRecent(int $limit = 50)
    {
        return ActivityLog::latest()->take($limit)->get();
    }

    /**
     * Get activity logs for a specific user.
     */
    public function getForUser(int $userId, int $limit = 50)
    {
        return ActivityLog::where('user_id', $userId)
            ->latest()
            ->take($limit)
            ->get();
    }

    /**
     * Get activity logs for a specific model.
     */
    public function getForModel(string $modelType, int $modelId, int $limit = 50)
    {
        return ActivityLog::where('model_type', $modelType)
            ->where('model_id', $modelId)
            ->latest()
            ->take($limit)
            ->get();
    }

    /**
     * Get activity logs by action.
     */
    public function getByAction(string $action, int $limit = 50)
    {
        return ActivityLog::where('action', $action)
            ->latest()
            ->take($limit)
            ->get();
    }

    /**
     * Delete old activity logs (older than N days).
     */
    public function deleteOldLogs(int $days = 90)
    {
        $date = Carbon::now()->subDays($days);
        return ActivityLog::where('created_at', '<', $date)->delete();
    }
}
