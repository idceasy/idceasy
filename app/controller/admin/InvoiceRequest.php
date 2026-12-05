<?php
/**
 * 后台：开票申请
 */
namespace app\controller\admin;

use think\Db;
use think\Response;

class InvoiceRequest extends Base
{
    protected string $perm = 'invoice_request';

    public function index(): Response
    {
        $status = (string)$this->request->param('status', '');
        $q = Db::table('invoice_request');
        if (in_array($status, ['pending', 'issued', 'rejected'], true)) $q->where('status', $status);
        $pagination = $q->order('id', 'desc')->paginate(20, $this->pageNo());
        foreach ($pagination['data'] as &$row) {
            $row['user'] = Db::table('user')->where('id', $row['user_id'])->find();
            $row['invoices'] = [];
            foreach (array_filter(explode(',', (string)$row['invoice_ids'])) as $iid) {
                $inv = Db::table('invoice')->where('id', (int)$iid)->find();
                if ($inv) $row['invoices'][] = $inv;
            }
        }
        unset($row);
        $counts = [
            'pending' => Db::table('invoice_request')->where('status', 'pending')->count(),
            'issued' => Db::table('invoice_request')->where('status', 'issued')->count(),
            'rejected' => Db::table('invoice_request')->where('status', 'rejected')->count(),
        ];
        return $this->view('invoice_request', [
            'title' => '开票申请', 'rows' => $pagination, 'status' => $status,
            'counts' => $counts, 'baseUrl' => admin_url('/invoice-requests'),
        ]);
    }

    public function issue(int $id): Response
    {
        if (!$this->request->isPost()) return $this->back();
        $row = Db::table('invoice_request')->where('id', $id)->find();
        if (!$row) return $this->error('记录不存在');
        if ((string)$row['status'] === 'issued') return $this->error('该申请已开票');
        $no = trim((string)$this->request->param('invoice_no'));
        if ($no === '') return $this->error('请填写发票号码');
        Db::table('invoice_request')->where('id', $id)->update([
            'status' => 'issued', 'invoice_no' => mb_substr($no, 0, 80),
            'reply' => mb_substr(trim((string)$this->request->param('reply')), 0, 250),
            'admin_id' => (int)(current_admin()['id'] ?? 0), 'issued_at' => now(), 'updated_at' => now(),
        ]);
        $this->logAction('开具发票', ['request_id' => $id, 'invoice_no' => $no, 'amount' => $row['amount']]);
        try {
            $user = Db::table('user')->where('id', $row['user_id'])->find();
            if ($user && $user['email']) {
                \app\service\Mailer::send($user['email'], '您的发票已开具', '<p>您好 ' . e($user['name'] ?: $user['email']) . '，</p><p>您申请的发票（' . e($row['title']) . '，金额 ' . money((float)$row['amount']) . '）已开具，发票号码：<strong>' . e($no) . '</strong>。</p><p>如需纸质发票请联系客服。</p>');
            }
        } catch (\Throwable $e) {
            log_write('invoice', '发票通知邮件失败: ' . $e->getMessage());
        }
        return $this->success('已标记为已开票', admin_url('/invoice-requests'));
    }

    public function reject(int $id): Response
    {
        if (!$this->request->isPost()) return $this->back();
        $row = Db::table('invoice_request')->where('id', $id)->find();
        if (!$row) return $this->error('记录不存在');
        $reason = trim((string)$this->request->param('reply'));
        if ($reason === '') return $this->error('请填写驳回原因');
        Db::table('invoice_request')->where('id', $id)->update([
            'status' => 'rejected', 'reply' => mb_substr($reason, 0, 250),
            'admin_id' => (int)(current_admin()['id'] ?? 0), 'updated_at' => now(),
        ]);
        $this->logAction('驳回开票申请', ['request_id' => $id, 'reason' => $reason]);
        return $this->success('已驳回', admin_url('/invoice-requests'));
    }
}
