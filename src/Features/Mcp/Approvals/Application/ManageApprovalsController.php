<?php

namespace Features\Mcp\Approvals\Application;

use App\Models\Organization;
use Features\Mcp\Approvals\Infrastructure\McpApproval;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Infrastructure\Tenant\TenantContext;

final readonly class ManageApprovalsController
{
    public function __construct(
        private ManageApprovals $approvals,
        private OperationApprovals $operations,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->approvals->forOwner($request->user(), $this->organization())
            ->with('connection:id,client_name')->latest()->orderBy('id')->paginate(25)->through($this->present(...)));
    }

    public function show(Request $request, string $approval): JsonResponse
    {
        return response()->json(['data' => $this->present(
            $this->approvals->forOwner($request->user(), $this->organization())
                ->with('connection:id,client_name')->findOrFail($approval)
        )]);
    }

    public function approve(Request $request, string $approval): JsonResponse
    {
        return $this->decide($request, $approval, true);
    }

    public function reject(Request $request, string $approval): JsonResponse
    {
        return $this->decide($request, $approval, false);
    }

    private function decide(Request $request, string $approval, bool $approve): JsonResponse
    {
        return response()->json(['data' => $this->present(
            $this->approvals->decide($request->user(), $this->organization(), $approval, $approve)
                ->load('connection:id,client_name')
        )]);
    }

    private function organization(): Organization
    {
        $organization = TenantContext::getOrganization();
        abort_if($organization === null, 403);

        return $organization;
    }

    /** @return array<string, mixed> */
    private function present(McpApproval $approval): array
    {
        $target = $approval->action === 'delete_monitor'
            ? ['id' => $approval->payload['monitor_id'], 'name' => $approval->payload['monitor_name']]
            : null;

        return [
            'id' => $approval->id,
            'connection_id' => $approval->connection_id,
            'client_name' => $approval->connection?->client_name,
            'action' => $approval->action,
            'status' => $approval->status(),
            'target' => $target,
            'description' => $this->operations->operation($approval->action, required: false)['description'] ?? null,
            'preview' => $this->operations->preview($approval),
            'result' => $approval->payload['result'] ?? null,
            'expires_at' => $approval->expires_at->toISOString(),
            'decided_at' => $approval->decided_at?->toISOString(),
        ];
    }
}
