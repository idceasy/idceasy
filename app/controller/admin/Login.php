<?php
/**
 * 后台登录
 */
namespace app\controller\admin;

use think\Controller;
use think\Db;
use think\Response;
use think\Session;

class Login extends Controller
{
    protected string $theme = 'admin';

    public function index(): Response
    {
        if (current_admin()) return Response::redirect(admin_url('/'));
        if ($this->request->isPost()) {
            $username = trim((string)$this->request->param('username'));
            $password = (string)$this->request->param('password');
            $ip = client_ip();
            $lock = login_locked('admin', $username, $ip, (int)cfg('login_max_attempts', 5), 900);
            if ($lock['blocked']) {
                return $this->error('尝试次数过多，请 ' . max(1, (int)ceil($lock['retry'] / 60)) . ' 分钟后再试');
            }
            $admin = Db::table('admin')->where('username', $username)->find();
            if (!$admin || !password_verify($password, $admin['password'])) {
                login_attempt('admin', $username, $ip, false);
                return $this->error('用户名或密码错误');
            }
            if ((int)$admin['status'] !== 1) return $this->error('该账户已被禁用');
            login_attempt('admin', $username, $ip, true);
            Session::regenerate();
            if ((int)($admin['totp_enabled'] ?? 0) === 1 && (string)($admin['totp_secret'] ?? '') !== '') {
                Session::set('2fa_aid', (int)$admin['id']);
                Session::set('2fa_at', time());
                return Response::redirect(admin_url('/2fa'));
            }
            Session::set('aid', (int)$admin['id']);
            Session::forget('admin_tries');
            Session::forget('admin_until');
            Db::table('admin')->where('id', $admin['id'])->update([
                'last_login_at' => now(), 'last_login_ip' => client_ip(),
            ]);
            Db::table('admin_log')->insert([
                'admin_id' => $admin['id'], 'action' => '登录后台', 'detail' => '',
                'ip' => client_ip(), 'created_at' => now(),
            ]);
            hook('admin.login', ['admin_id' => (int)$admin['id']]);
            if ((string)cfg('admin_login_notify', '0') === '1') {
                try {
                    notify_event('admin.login', ['admin_id' => (int)$admin['id'], 'ip' => client_ip()], [
                        'title' => '管理员登录提醒',
                        'content' => $admin['username'] . ' 于 ' . now() . ' 从 ' . client_ip() . ' 登录后台',
                        'admin' => true,
                    ]);
                } catch (\Throwable $e) {}
            }
            return Response::redirect(admin_url('/'));
        }
        return $this->view('login');
    }

    public function logout(): Response
    {
        Session::forget('aid');
        Session::forget('2fa_aid');
        Session::forget('2fa_at');
        Session::regenerate();
        return Response::redirect(admin_url('/login'));
    }
}
