<?php

namespace App\Http\Controllers\API;

use App\Exceptions\Api\ForbiddenException;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\PlanVisitReportRequest;
use App\Http\Requests\API\PlanVisitTeamReportRequest;
use App\Support\PlanVisitWeeklyReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class PlanVisitReportController extends Controller
{
    public function __construct(protected PlanVisitWeeklyReport $report) {}

    /**
     * Weekly Plan Visit report of the authenticated user.
     * GET /planvisit/report
     *
     * Always the caller's own numbers: `user_id` and `cluster_id` are neither used nor validated.
     */
    public function mine(PlanVisitReportRequest $request): JsonResponse
    {
        $user = Auth::user();

        if (! $user->can('ViewAny:PlanVisit')) {
            throw new ForbiddenException('Anda tidak memiliki akses untuk melihat laporan plan visit');
        }

        return $this->respond(
            $this->report->forUser($user, $request->reportWeek()),
            'Laporan plan visit berhasil diambil',
        );
    }

    /**
     * Weekly Plan Visit report of every sales in the caller's organizational scope.
     * GET /planvisit/report/team
     */
    public function team(PlanVisitTeamReportRequest $request): JsonResponse
    {
        $user = Auth::user();

        if (! $user->can('View:LaporanPlanVisit')) {
            throw new ForbiddenException('Anda tidak memiliki akses untuk melihat laporan plan visit tim');
        }

        return $this->respond(
            $this->report->forTeam(
                $user,
                $request->reportWeek(),
                $request->clusterId(),
                $request->userId(),
            ),
            'Laporan plan visit tim berhasil diambil',
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(array $data, string $message): JsonResponse
    {
        return response()->json([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => $message,
            ],
            'data' => $data,
            'errors' => null,
        ]);
    }
}
