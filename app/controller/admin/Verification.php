<?php
/**
 * 后台：实名认证审核
 */
namespace app\controller\admin;

use app\service\Verification as VerificationService;
use think\Db;
use think\Plugin;
use think\Response;

class Verification extends Base
{
    protected string $perm = 'verification';

    public function index(): Response
    {
        $status = (string)$this->request->param('status', '');
        $type = (string)$this->request->param('type', '');
        $keyword = trim((string)$this->request->param('keyword', ''));
        $q = Db::table('verification');
        if (in_array($status, ['pending', 'approved', 'rejected', 'expired'], true)) $q->where('status', $status);
        if (in_array($type, ['personal', 'company'], true)) $q->where('type', $type);
        if ($keyword !== '') {
            $q->whereRaw('(real_name LIKE ? OR company_name LIKE ? OR contact_phone LIKE ? OR user_id = ?)',
                ['%' . $keyword . '%', '%' . $keyword . '%', '%' . $keyword . '%', (int)$keyword]);
        }
        $pagination = $q->order('id', 'desc')->paginate(20, $this->pageNo());
        foreach ($pagination['data'] as &$row) {
            $row['user'] = Db::table('user')->where('id', $row['user_id'])->find();
            $row['driver_title'] = Plugin::info('verification', (string)$row['driver'])['title'] ?? $row['driver'];
            $row['masked_name'] = $row['type'] === 'company'
                ? VerificationService::maskCompany((string)$row['company_name'])
                : VerificationService::maskName((string)$row['real_name']);
            $row['masked_id'] = VerificationService::maskId(VerificationService::idNumber($row));
        }
        unset($row);
        $counts = [
            'pending' => Db::table('verification')->where('status', 'pending')->count(),
            'approved' => Db::table('verification')->where('status', 'approved')->count(),
            'rejected' => Db::table('verification')->where('status', 'rejected')->count(),
        ];
        return $this->view('verification_list', [
            'title' => '实名认证', 'rows' => $pagination, 'status' => $status, 'type' => $type,
            'keyword' => $keyword, 'counts' => $counts, 'baseUrl' => admin_url('/verifications'),
        ]);
    }

    public function detail(int $id): Response
    {
        $record = VerificationService::find($id);
        if (!$record) return $this->error('记录不存在', admin_url('/verifications'));
        $user = Db::table('user')->where('id', $record['user_id'])->find();
        $logs = Db::table('verification_log')->where('verification_id', $id)->order('id', 'desc')->select();
        $driverInfo = Plugin::info('verification', (string)$record['driver']);
        return $this->view('verification_detail', [
            'title' => '实名认证详情', 'record' => $record, 'user' => $user, 'logs' => $logs,
            'driverInfo' => $driverInfo,
            'idPlain' => VerificationService::idNumber($record),
            'maskedName' => $record['type'] === 'company'
                ? VerificationService::maskCompany((string)$record['company_name'])
                : VerificationService::maskName((string)$record['real_name']),
            'maskedId' => VerificationService::maskId(VerificationService::idNumber($record)),
            'statusLabels' => VerificationService::labels(),
        ]);
    }

    /** 证件图片：文件位于 data 目录，必须后台鉴权后读取 */
    public function image(int $id, string $side): Response
    {
        $record = VerificationService::find($id);
        if (!$record) return Response::text('not found', 404);
        $map = ['front' => 'id_front', 'back' => 'id_back', 'license' => 'license_img'];
        $key = $map[$side] ?? '';
        if ($key === '' || empty($record[$key])) return Response::text('not found', 404);
        $read = \app\service\Upload::kycRead((string)$record[$key]);
        if (empty($read['ok'])) return Response::text((string)($read['error'] ?? 'not found'), 404);
        return new Response((string)file_get_contents((string)$read['file']), 200, [
            'Content-Type' => (string)$read['mime'],
            'Cache-Control' => 'private, max-age=60, no-transform',
            'Content-Disposition' => 'inline; filename="kyc-' . $id . '-' . $side . '"',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    public function review(int $id): Response
    {
        if (!$this->request->isPost()) return $this->back();
        $action = (string)$this->request->param('action', 'approve');
        $message = trim((string)$this->request->param('message'));
        $adminId = (int)(current_admin()['id'] ?? 0);
        $res = $action === 'reject'
            ? VerificationService::reject($id, $adminId, $message)
            : VerificationService::approve($id, $adminId, $message);
        $this->logAction('实名审核', ['verification_id' => $id, 'action' => $action, 'message' => $message]);
        if (empty($res['ok'])) return $this->error((string)($res['error'] ?? '操作失败'), admin_url('/verification/' . $id));
        return $this->success((string)($res['message'] ?? '操作完成'), admin_url('/verifications'));
    }

    /** 主动向上游查询异步核验结果 */
    public function query(int $id): Response
    {
        if (!$this->request->isPost()) return $this->back();
        $record = VerificationService::find($id);
        if (!$record) return $this->error('记录不存在');
        if ((string)$record['ref'] === '') return $this->error('该记录没有上游流水号，无法查询');
        try {
            $driver = Plugin::make('verification', (string)$record['driver'], Plugin::config('verification', (string)$record['driver']));
            $res = $driver->query((string)$record['ref']);
        } catch (\Throwable $e) {
            return $this->error('查询失败：' . $e->getMessage());
        }
        if (empty($res['ok'])) return $this->error((string)($res['error'] ?? '查询失败'));
        Db::table('verification')->where('id', $id)->update([
            'status' => (string)($res['status'] ?? 'pending'),
            'message' => mb_substr((string)($res['message'] ?? ''), 0, 250),
            'updated_at' => now(),
        ]);
        VerificationService::log($id, (int)$record['user_id'], 'queried', ['status' => $res['status'] ?? '']);
        VerificationService::syncUser((int)$record['user_id']);
        return $this->success('上游状态：' . VerificationService::label((string)($res['status'] ?? 'pending')));
    }
}
