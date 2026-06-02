<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Interfaces\ActivityLogRepositoryInterface;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function __construct(private ActivityLogRepositoryInterface $activityLogRepository)
    {
    }

    /**
     * Get all activity logs.
     */
    public function index(Request $request)
    {
        $perPage = $request->query('per_page', 15);
        $logs = $this->activityLogRepository->getAll($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Activity logs retrieved successfully',
            'data' => $logs,
        ]);
    }

    /**
     * Get recent activity logs.
     */
    public function recent(Request $request)
    {
        $limit = $request->query('limit', 50);
        $logs = $this->activityLogRepository->getRecent($limit);

        return response()->json([
            'success' => true,
            'message' => 'Recent activity logs retrieved successfully',
            'data' => $logs,
        ]);
    }

    /**
     * Get activity logs for a specific user.
     */
    public function userLogs($userId, Request $request)
    {
        $limit = $request->query('limit', 50);
        $logs = $this->activityLogRepository->getForUser($userId, $limit);

        return response()->json([
            'success' => true,
            'message' => 'User activity logs retrieved successfully',
            'data' => $logs,
        ]);
    }

    /**
     * Get activity logs for a specific model.
     */
    public function modelLogs($modelType, $modelId, Request $request)
    {
        $limit = $request->query('limit', 50);
        $logs = $this->activityLogRepository->getForModel($modelType, $modelId, $limit);

        return response()->json([
            'success' => true,
            'message' => 'Model activity logs retrieved successfully',
            'data' => $logs,
        ]);
    }

    /**
     * Get activity logs by action.
     */
    public function actionLogs($action, Request $request)
    {
        $limit = $request->query('limit', 50);
        $logs = $this->activityLogRepository->getByAction($action, $limit);

        return response()->json([
            'success' => true,
            'message' => 'Action activity logs retrieved successfully',
            'data' => $logs,
        ]);
    }

    /**
     * Get single activity log.
     */
    public function show($id)
    {
        try {
            $log = $this->activityLogRepository->getById($id);

            return response()->json([
                'success' => true,
                'message' => 'Activity log retrieved successfully',
                'data' => $log,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Activity log not found',
            ], 404);
        }
    }
}
