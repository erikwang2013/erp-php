<?php

/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */
declare(strict_types=1);

namespace app\controller\workflow;

use app\admin\controller\BaseController;
use app\model\ApprovalInstance;
use app\model\ApprovalNode;
use app\model\ApprovalRecord;
use app\model\ApprovalWorkflow;
use app\service\workflow\ApprovalNotifier;
use support\Request;
use support\Response;

/**
 * 审批管理
 *
 * 旁路副作用（一律追加在状态落库之后，异常只记日志、不影响审批主流程）：
 *  - 站内通知（type=approval, source_type=approval_instance）
 *  - Webhook 事件 approval.submitted / approval.approved / approval.rejected（经 Redis 队列异步投递）
 * 两者实现见 app/service/workflow/ApprovalNotifier.php
 */
#[\erikwang2013\apidoc\annotation\Tag('审批工作流')]
#[\erikwang2013\apidoc\annotation\Title('审批')]
#[\erikwang2013\apidoc\annotation\Group('审批工作流')]

class ApprovalController extends BaseController
{
    /**
     * 单据类型 registry —— target_ref 派生键的唯一语义源（供批7契约矩阵引用）。
     *
     * 实测取值（2026-09-07，真库 erp_approval_instance / erp_approval_workflow 业务行均为 0；
     * target_type 由客户端 submit 自由传入、后端无白名单）的证据来源：
     *  - erp_approval_workflow.target_type 列注释: purchase_apply/purchase_order/expense/leave/other
     *  - Flutter workflow 提交流提示文案: '如 purchase_order / expense'
     *  - oms rma 审批走专用 in-table 字段(erp_oms_rma.approved_by/approved_at)，
     *    oms_order 无审批动作端点 → 实际不会出现 'rma'/'oms_order' 的 instance
     *
     * 仅注册存在对应 /admin/v1/{resource}/{id} show 端点的取值；registry 外取值
     * （如列注释遗留的 leave/other，无独立单据资源）target_id 保持 raw int、target_ref=null。
     * 键 → 资源路由前缀（客户端据此拼下钻 URL，值本身不参与编码逻辑）。
     */
    private const TARGET_REGISTRY = [
        'sales_order' => 'sales/order',
        'purchase_apply' => 'purchase/apply',
        'purchase_order' => 'purchase/order',
        'expense' => 'finance/expense',
    ];

    /**
     * 审批详情
     */
    #[\erikwang2013\apidoc\annotation\Title('审批详情')]
    #[\erikwang2013\apidoc\annotation\Desc('根据ID获取审批实例详情：实例平字段 + 流程/当前节点名称 + 审批记录时间线 + target_ref 单据引用')]
    #[\erikwang2013\apidoc\annotation\Url('/admin/v1/approval/{id}')]
    #[\erikwang2013\apidoc\annotation\Method('GET')]
    #[\erikwang2013\apidoc\annotation\Author('erik')]
    #[\erikwang2013\apidoc\annotation\Tag('审批工作流')]
    #[\erikwang2013\apidoc\annotation\Param(name:'id', type:'string', require:true, desc:'审批实例ID(hashid)')]
    #[\erikwang2013\apidoc\annotation\Returned('code', type:'int', desc:'业务代码')]
    #[\erikwang2013\apidoc\annotation\Returned('message', type:'string', desc:'业务信息')]
    #[\erikwang2013\apidoc\annotation\Returned('data', type:'object', desc:'审批详情(含 records 时间线与 workflow_name/current_node_name/target_ref)')]

    public function show(Request $request, string $id): Response
    {
        $validator = validator($request->all(), [
            'id' => 'string',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }
        $instanceId = $this->decodeIdSafe($id);
        if (!$instanceId) {
            return $this->fail($this->trans('Invalid approval instance ID'), 400);
        }

        // 平字段 + workflow 名称 + 当前节点名称（current_node_id=0 或节点已删 → leftJoin 得 null）
        $row = ApprovalInstance::query()
            ->leftJoin('approval_workflow', 'approval_workflow.id', '=', 'approval_instance.workflow_id')
            ->leftJoin('approval_node', 'approval_node.id', '=', 'approval_instance.current_node_id')
            ->leftJoin('admin_user', 'admin_user.id', '=', 'approval_instance.submitter_id')
            ->where('approval_instance.id', $instanceId)
            ->select(
                'approval_instance.*',
                'approval_workflow.name as workflow_name',
                'approval_node.name as current_node_name',
                // 提交人姓名（提交人被删 → leftJoin 得 null，客户端回退显示 submitter_id）
                'admin_user.real_name as submitter_name'
            )
            ->first();
        if (!$row) {
            return $this->fail($this->trans('Approval instance not found'), 404);
        }

        $data = $this->encodeIds($row->toArray(), ['id', 'workflow_id', 'submitter_id', 'current_node_id']);
        $targetType = (string) ($data['target_type'] ?? '');
        // 下钻引用：registry 内类型 target_id → hashid；registry 外 target_id 原样 raw int 且 target_ref=null
        $data['target_ref'] = isset(self::TARGET_REGISTRY[$targetType]) ? $this->encodeId((int) $data['target_id']) : null;

        // 审批记录时间线（按时间升序）：行级 id/instance_id/node_id/approver_id hashid，
        // 操作人名经 admin_user.real_name join 带出（erp_admin_user 无 name 列）
        $records = ApprovalRecord::query()
            ->leftJoin('admin_user', 'admin_user.id', '=', 'approval_record.approver_id')
            ->where('approval_record.instance_id', $instanceId)
            ->select('approval_record.*', 'admin_user.real_name as operator_name')
            ->orderBy('approval_record.created_at')
            ->orderBy('approval_record.id')
            ->get()
            ->map(fn ($r) => $this->encodeIds($r->toArray(), ['id', 'instance_id', 'node_id', 'approver_id']));
        $data['records'] = $records->all();

        return $this->success($data);
    }

    /**
     * 提交审批
     */
    #[\erikwang2013\apidoc\annotation\Title('提交审批')]
    #[\erikwang2013\apidoc\annotation\Desc('将指定单据提交到工作流审批，创建审批实例并进入第一个审批节点')]
    #[\erikwang2013\apidoc\annotation\Method('POST')]
    #[\erikwang2013\apidoc\annotation\Author('erik')]
    #[\erikwang2013\apidoc\annotation\Tag('审批工作流')]
    #[\erikwang2013\apidoc\annotation\Param(name:'id', type:'string', require:true, desc:'工作流ID(hashid)')]
    #[\erikwang2013\apidoc\annotation\Param(name:'target_type', type:'string', require:true, desc:'单据类型')]
    #[\erikwang2013\apidoc\annotation\Param(name:'target_id', type:'string', require:true, desc:'单据ID(hashid，兼容数字串)')]
    #[\erikwang2013\apidoc\annotation\Returned('code', type:'int', desc:'业务代码')]
    #[\erikwang2013\apidoc\annotation\Returned('message', type:'string', desc:'业务信息')]
    #[\erikwang2013\apidoc\annotation\Returned('data', type:'object', desc:'审批实例')]

    public function submit(Request $request, string $id): Response
    {
        // target_id 不设 'string' 规则：前端（Angular mgmt.ts 声明 type:'number'）可能下发 JSON 数字，
        // 而约定契约为 hashid 字符串，故两种形态都收，类型校验交给 decodeFlexibleId。
        $validator = validator($request->all(), [
            'id' => 'string',
            'target_type' => 'string',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }
        $workflowId = $this->decodeId($id);
        $workflow = ApprovalWorkflow::find($workflowId);
        if (!$workflow || !$workflow->enabled) {
            return $this->fail($this->trans('Workflow not found or disabled'), 404);
        }

        $targetType = $request->input('target_type', '');
        // (int)$raw 会把 hashid 静默截成 0/错误 ID —— 取不到就 422，别拿 (int) 兜底
        $targetId = $this->decodeFlexibleId($request->input('target_id'));
        if (!$targetType || $targetId === null || $targetId <= 0) {
            return $this->fail($this->trans('Document type and ID cannot be empty'), 422);
        }

        // 检查是否已有审批实例
        $exists = ApprovalInstance::where('target_type', $targetType)->where('target_id', $targetId)->first();
        if ($exists) {
            return $this->fail($this->trans('This document has already been submitted for approval'), 422);
        }

        $firstNode = ApprovalNode::where('workflow_id', $workflow->id)->orderBy('seq')->first();
        if (!$firstNode) {
            return $this->fail($this->trans('The workflow has no approval nodes configured'), 422);
        }

        $instance = new ApprovalInstance();
        $instance->id = $this->generateId();
        $instance->workflow_id = $workflow->id;
        $instance->target_type = $targetType;
        $instance->target_id = $targetId;
        $instance->submitter_id = (int)($request->adminId ?? 0);
        $instance->current_node_id = $firstNode->id;
        $instance->status = 0;
        $instance->submitted_at = date('Y-m-d H:i:s');
        $instance->save();

        // 通知首个节点审批人（approver_type 非「指定人」时 nodeApproverId 返 0 → 静默跳过）
        ApprovalNotifier::notify(
            ApprovalNotifier::nodeApproverId($firstNode),
            (int) $instance->submitter_id,
            $this->trans('Approval pending your review'),
            $this->trans('A new :type document is awaiting your approval', ['type' => $targetType]),
            (int) $instance->id
        );
        ApprovalNotifier::webhook('approval.submitted', [
            'instance_id' => $this->encodeId((int) $instance->id),
            'workflow_id' => $this->encodeId((int) $workflow->id),
            'target_type' => $targetType,
            'target_id' => $this->encodeId($targetId),
            'submitter_id' => $this->encodeId((int) $instance->submitter_id),
            'node_id' => $this->encodeId((int) $firstNode->id),
            'submitted_at' => $instance->submitted_at,
        ]);

        return $this->success($this->encodeIds($instance->toArray()), $this->trans('Submitted successfully'));
    }

    /**
     * 审批通过
     */
    #[\erikwang2013\apidoc\annotation\Title('审批通过')]
    #[\erikwang2013\apidoc\annotation\Desc('通过当前节点的审批，流转到下一个节点或完成审批')]
    #[\erikwang2013\apidoc\annotation\Method('POST')]
    #[\erikwang2013\apidoc\annotation\Author('erik')]
    #[\erikwang2013\apidoc\annotation\Tag('审批工作流')]
    #[\erikwang2013\apidoc\annotation\Param(name:'id', type:'string', require:true, desc:'审批实例ID(hashid)')]
    #[\erikwang2013\apidoc\annotation\Param(name:'comment', type:'string', default:'', desc:'审批意见')]
    #[\erikwang2013\apidoc\annotation\Returned('code', type:'int', desc:'业务代码')]
    #[\erikwang2013\apidoc\annotation\Returned('message', type:'string', desc:'业务信息')]
    #[\erikwang2013\apidoc\annotation\Returned('data', type:'array', desc:'空数组')]

    public function approve(Request $request, string $id): Response
    {
        $validator = validator($request->all(), [
            'id' => 'string',
            'comment' => 'string',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }
        $instanceId = $this->decodeId($id);
        $instance = ApprovalInstance::find($instanceId);
        if (!$instance) {
            return $this->fail($this->trans('Approval instance not found'), 404);
        }
        if ($instance->status !== 0) {
            return $this->fail($this->trans('The current status cannot be approved'), 422);
        }

        $comment = $request->input('comment', '');
        $approverId = (int)($request->adminId ?? 0);
        if (!$this->canActOnNode((int) $instance->current_node_id, $approverId)) {
            return $this->fail($this->trans('You are not the approver of the current node'), 403);
        }

        // 记录审批
        $record = new ApprovalRecord();
        $record->id = $this->generateId();
        $record->instance_id = $instance->id;
        $record->node_id = $instance->current_node_id;
        $record->approver_id = $approverId;
        $record->action = 1;
        $record->comment = $comment;
        $record->save();

        // 查找下一个节点
        $currentNode = ApprovalNode::find($instance->current_node_id);
        $nextNode = ApprovalNode::where('workflow_id', $instance->workflow_id)
            ->where('seq', '>', $currentNode->seq ?? 0)
            ->orderBy('seq')->first();

        $finished = $nextNode === null;
        if ($nextNode) {
            $instance->current_node_id = $nextNode->id;
        } else {
            $instance->status = 1;
            $instance->completed_at = date('Y-m-d H:i:s');
        }
        $instance->save();

        // 通知下一节点审批人（无下一节点时 nodeApproverId 返 0 → 跳过）与提交人；均排除本次操作人
        $targetType = (string) $instance->target_type;
        ApprovalNotifier::notify(
            ApprovalNotifier::nodeApproverId($nextNode),
            $approverId,
            $this->trans('Approval pending your review'),
            $this->trans('A :type document has been forwarded to you for approval', ['type' => $targetType]),
            (int) $instance->id
        );
        ApprovalNotifier::notify(
            (int) $instance->submitter_id,
            $approverId,
            $this->trans('Approval approved'),
            $finished
                ? $this->trans('Your :type document has been approved', ['type' => $targetType])
                : $this->trans('Your :type document passed this node and is awaiting further approval', ['type' => $targetType]),
            (int) $instance->id
        );
        ApprovalNotifier::webhook('approval.approved', [
            'instance_id' => $this->encodeId((int) $instance->id),
            'workflow_id' => $this->encodeId((int) $instance->workflow_id),
            'target_type' => $targetType,
            'target_id' => $this->encodeId((int) $instance->target_id),
            'approver_id' => $this->encodeId($approverId),
            'comment' => $comment,
            'finished' => $finished,
            'node_id' => $nextNode ? $this->encodeId((int) $nextNode->id) : null,
            'completed_at' => $instance->completed_at,
        ]);

        return $this->success([], $this->trans('Approval approved'));
    }

    /**
     * 驳回
     */
    #[\erikwang2013\apidoc\annotation\Title('驳回审批')]
    #[\erikwang2013\apidoc\annotation\Desc('驳回当前审批实例，需要填写驳回意见')]
    #[\erikwang2013\apidoc\annotation\Method('POST')]
    #[\erikwang2013\apidoc\annotation\Author('erik')]
    #[\erikwang2013\apidoc\annotation\Tag('审批工作流')]
    #[\erikwang2013\apidoc\annotation\Param(name:'id', type:'string', require:true, desc:'审批实例ID(hashid)')]
    #[\erikwang2013\apidoc\annotation\Param(name:'comment', type:'string', require:true, desc:'驳回意见')]
    #[\erikwang2013\apidoc\annotation\Returned('code', type:'int', desc:'业务代码')]
    #[\erikwang2013\apidoc\annotation\Returned('message', type:'string', desc:'业务信息')]
    #[\erikwang2013\apidoc\annotation\Returned('data', type:'array', desc:'空数组')]

    public function reject(Request $request, string $id): Response
    {
        $validator = validator($request->all(), [
            'id' => 'string',
            'comment' => 'string',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }
        $instanceId = $this->decodeId($id);
        $instance = ApprovalInstance::find($instanceId);
        if (!$instance) {
            return $this->fail($this->trans('Approval instance not found'), 404);
        }
        if ($instance->status !== 0) {
            return $this->fail($this->trans('The current status cannot be approved'), 422);
        }

        $comment = $request->input('comment', '');
        if (empty($comment)) {
            return $this->fail($this->trans('The rejection comment cannot be empty'), 422);
        }

        $approverId = (int)($request->adminId ?? 0);
        if (!$this->canActOnNode((int) $instance->current_node_id, $approverId)) {
            return $this->fail($this->trans('You are not the approver of the current node'), 403);
        }

        // 记录审批
        $record = new ApprovalRecord();
        $record->id = $this->generateId();
        $record->instance_id = $instance->id;
        $record->node_id = $instance->current_node_id;
        $record->approver_id = $approverId;
        $record->action = 2;
        $record->comment = $comment;
        $record->save();

        $instance->status = 2;
        $instance->completed_at = date('Y-m-d H:i:s');
        $instance->save();

        // 通知提交人（驳回意见必填，一并带上）
        $targetType = (string) $instance->target_type;
        ApprovalNotifier::notify(
            (int) $instance->submitter_id,
            $approverId,
            $this->trans('Approval rejected'),
            $this->trans('Your :type document was rejected: :comment', ['type' => $targetType, 'comment' => $comment]),
            (int) $instance->id
        );
        ApprovalNotifier::webhook('approval.rejected', [
            'instance_id' => $this->encodeId((int) $instance->id),
            'workflow_id' => $this->encodeId((int) $instance->workflow_id),
            'target_type' => $targetType,
            'target_id' => $this->encodeId((int) $instance->target_id),
            'approver_id' => $this->encodeId($approverId),
            'comment' => $comment,
            'completed_at' => $instance->completed_at,
        ]);

        return $this->success([], $this->trans('Rejected'));
    }

    /**
     * 撤回审批
     */
    #[\erikwang2013\apidoc\annotation\Title('撤回审批')]
    #[\erikwang2013\apidoc\annotation\Desc('撤回由当前用户提交的审批实例，仅提交人可操作')]
    #[\erikwang2013\apidoc\annotation\Method('POST')]
    #[\erikwang2013\apidoc\annotation\Author('erik')]
    #[\erikwang2013\apidoc\annotation\Tag('审批工作流')]
    #[\erikwang2013\apidoc\annotation\Param(name:'id', type:'string', require:true, desc:'审批实例ID(hashid)')]
    #[\erikwang2013\apidoc\annotation\Returned('code', type:'int', desc:'业务代码')]
    #[\erikwang2013\apidoc\annotation\Returned('message', type:'string', desc:'业务信息')]
    #[\erikwang2013\apidoc\annotation\Returned('data', type:'array', desc:'空数组')]

    public function withdraw(Request $request, string $id): Response
    {
        $validator = validator($request->all(), [
            'id' => 'string',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }
        $instanceId = $this->decodeId($id);
        $instance = ApprovalInstance::find($instanceId);
        if (!$instance) {
            return $this->fail($this->trans('Approval instance not found'), 404);
        }
        if ($instance->status !== 0) {
            return $this->fail($this->trans('The current status cannot be withdrawn'), 422);
        }

        $submitterId = (int)($request->adminId ?? 0);
        if ((int) $instance->submitter_id !== $submitterId) {
            return $this->fail($this->trans('Only the submitter can withdraw'), 403);
        }

        $instance->status = 3;
        $instance->completed_at = date('Y-m-d H:i:s');
        $instance->save();

        return $this->success([], $this->trans('Withdrawn'));
    }

    /**
     * 我的审批列表
     * })
     */
    #[\erikwang2013\apidoc\annotation\Title('我的审批列表')]
    #[\erikwang2013\apidoc\annotation\Desc('获取当前用户待审批的审批实例分页列表')]
    #[\erikwang2013\apidoc\annotation\Url('/admin/v1/approval/my')]
    #[\erikwang2013\apidoc\annotation\Method('GET')]
    #[\erikwang2013\apidoc\annotation\Author('erik')]
    #[\erikwang2013\apidoc\annotation\Tag('审批工作流')]
    #[\erikwang2013\apidoc\annotation\Param(name:'page', type:'int', default:1, desc:'页码')]
    #[\erikwang2013\apidoc\annotation\Param(name:'limit', type:'int', default:15, desc:'每页条数')]
    #[\erikwang2013\apidoc\annotation\Param(name:'keyword', type:'string', default:'', desc:'搜索关键词（单据类型 target_type）')]
    #[\erikwang2013\apidoc\annotation\Returned('code', type:'int', desc:'业务代码')]
    #[\erikwang2013\apidoc\annotation\Returned('message', type:'string', desc:'业务信息')]
    #[\erikwang2013\apidoc\annotation\Returned('list', type:'array', desc:'待审批列表')]
    #[\erikwang2013\apidoc\annotation\Returned('total', type:'int', desc:'总条数')]
    #[\erikwang2013\apidoc\annotation\Returned('page', type:'int', desc:'当前页码')]
    #[\erikwang2013\apidoc\annotation\Returned('limit', type:'int', desc:'每页条数')]

    public function myApprovals(Request $request): Response
    {
        $validator = validator($request->all(), [
            'page' => 'integer',
            'limit' => 'integer',
            'keyword' => 'string',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }
        [$page, $limit] = $this->pageParams($request);
        $keyword = (string) $request->input('keyword', '');
        $approverId = (int)($request->adminId ?? 0);

        // 找到当前审批人是自己的节点
        $nodeIds = ApprovalNode::where('approver_type', 1)
            ->where('approver_id', $approverId)
            ->pluck('id')
            ->toArray();

        if (empty($nodeIds)) {
            return $this->success(['list' => [], 'total' => 0, 'page' => $page, 'limit' => $limit]);
        }

        $query = ApprovalInstance::query()->where('status', 0)
            ->whereIn('current_node_id', $nodeIds);

        // 实例行上唯一的文本列即 target_type，搜索框按它过滤（不搜 target_id：该列是雪花 ID，对外是 hashid）
        if ($keyword !== '') {
            $query->where('target_type', 'like', "%{$keyword}%");
        }

        $total = $query->count();
        $list = $query->offset(($page - 1) * $limit)
            ->limit($limit)->orderBy('id', 'desc')
            ->get()->map(fn ($item) => $this->encodeIds($item->toArray(), ['id', 'workflow_id', 'target_id', 'submitter_id', 'current_node_id']));

        return $this->successPage($list, $total, $page, $limit);
    }

    /**
     * Whether the user may act on the given node: designated approver (type 1) or role member (type 2).
     */
    private function canActOnNode(int $nodeId, int $userId): bool
    {
        $node = ApprovalNode::find($nodeId);
        if (!$node || $userId <= 0) {
            return false;
        }
        $type = (int) $node->approver_type;
        if ($type === 1) {
            return (int) $node->approver_id === $userId;
        }
        if ($type === 2) {
            $user = \app\model\AdminUser::find($userId);

            return $user !== null && $user->roles->pluck('id')->map(fn ($id) => (int) $id)->contains((int) $node->role_id);
        }

        return true;
    }
}
