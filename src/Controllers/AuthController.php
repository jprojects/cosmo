<?php
declare(strict_types=1);

namespace Cosmo\Controllers;

use Cosmo\Core\HttpException;
use Cosmo\Core\Log;
use Cosmo\Core\Session;

final class AuthController extends Controller
{
    public function login(): void
    {
        if ($this->app->auth->user() !== null) {
            $this->app->redirect($this->app->url('home'));
        }
        $error = null;
        $username = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $username = mb_substr($this->str('username'), 0, 64);
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            if (!Session::checkCsrf($_POST['_csrf'] ?? null)) {
                $error = 'El formulario ha caducado. Vuelve a intentarlo.';
            } elseif ($username === '' || $password === '') {
                $error = 'Escribe el usuario y la contraseña';
            } else {
                $intended = (string) Session::get('intended', '');
                $error = $this->app->auth->attempt($username, $password, $this->app->clientIp());
                if ($error === null) {
                    $this->app->activity()->log($username, 'login', null);
                    $this->app->redirect($this->intendedUrl($intended));
                }
            }
        }
        $this->renderLogin($error, $username, $error !== null ? 401 : 200);
    }

    public function logout(): void
    {
        $this->requirePost();
        $user = $this->app->auth->user();
        if ($user !== null) {
            $this->app->activity()->log($user->username, 'logout', null);
        }
        // Entró con AFI Login: se ofrece salir también de allí (un enlace, no una redirección: la CSP de Cosmo
        // (form-action 'self') no deja que el envío de un formulario acabe en otro dominio)
        $afiLogout = null;
        if (Session::get('auth_method') === 'afi' && ($afi = $this->app->afiLogin()->oidcClient()) !== null) {
            $afiLogout = $afi->logoutUrl($this->app->afiLogin()->postLogoutUri(), is_string(Session::get('afi_id_token')) ? Session::get('afi_id_token') : null);
        }
        $this->app->auth->logout();
        if ($afiLogout !== null) {
            Session::set('afi_logout_url', $afiLogout);
        }
        $this->app->redirect($this->app->url('login'));
    }

    /** «Entrar con AFI»: al login único, que vuelve a afi-callback. */
    public function afiStart(): void
    {
        $afi = $this->app->afiLogin()->oidcClient() ?? throw new HttpException(404, 'AFI Login no está configurado en Cosmo');
        if ($this->app->auth->user() !== null) {
            $this->app->redirect($this->app->url('home'));
        }
        $this->app->redirect($afi->loginUrl((string) Session::get('intended', '')));
    }

    public function afiCallback(): void
    {
        $afi = $this->app->afiLogin()->oidcClient() ?? throw new HttpException(404, 'AFI Login no está configurado en Cosmo');
        try {
            $user = $afi->callback($_GET);
        } catch (\AfiLoginException $e) {
            Log::warning('AFI Login: ' . $e->getMessage(), ['ip' => $this->app->clientIp()]);
            $this->renderLogin(match ($e->error) {
                'access_denied' => 'Tu cuenta de AFI no tiene acceso a Cosmo.',
                'state' => 'El acceso ha caducado o viene de otra pestaña. Vuelve a probar.',
                'unreachable' => 'AFI Login no responde. Entra con tu usuario de Cosmo.',
                default => 'No se ha podido entrar con AFI. Vuelve a probar o entra con tu usuario de Cosmo.',
            }, '', 401);
            return;
        }

        $username = $this->app->auth->usernameForAfi($user['username']);
        if ($username === null) {
            Log::warning('AFI Login: {email} no está vinculado a ningún usuario de Cosmo', ['email' => $user['username'], 'ip' => $this->app->clientIp()]);
            $this->renderLogin('Tu cuenta de AFI (' . $user['username'] . ') no está vinculada a ningún usuario de Cosmo: falta \'afi\' en su usuario de la configuración.', '', 403);
            return;
        }
        // Cosmo controla todas las instalaciones: por defecto exige haber entrado con la verificación en dos pasos
        $amr = (array) ($user['claims']['amr'] ?? []);
        if ($this->app->afiLogin()->require2fa() && !in_array('otp', $amr, true)) {
            Log::warning('AFI Login: {email} ha entrado sin verificación en dos pasos', ['email' => $user['username']]);
            $this->renderLogin('Para entrar en Cosmo con AFI hace falta la verificación en dos pasos: actívala en tu cuenta de AFI Login.', '', 403);
            return;
        }
        if (!$this->app->auth->loginAs($username, 'afi')) {
            $this->renderLogin('Ese usuario de Cosmo está desactivado.', '', 403);
            return;
        }
        Session::set('afi_id_token', $user['id_token']);
        $this->app->activity()->log($username, 'login', null, true, 'AFI Login · ' . $user['username']);
        $this->app->redirect($this->intendedUrl((string) ($user['return'] ?? '')));
    }

    /** Solo rutas internas (index.php?r=…) */
    private function intendedUrl(string $intended): string
    {
        return $intended !== '' && preg_match('/^r=[a-z-]+(&|$)/', $intended) ? 'index.php?' . $intended : $this->app->url('home');
    }

    private function renderLogin(?string $error, string $username, int $status): void
    {
        $afiLogout = Session::get('afi_logout_url');
        Session::remove('afi_logout_url');
        $this->render('login', [
            'title' => 'Iniciar sesión',
            'error' => $error,
            'username' => $username,
            'noUsers' => empty($this->app->config['users']),
            'afi' => $this->app->afiLogin()->oidcClient() !== null,
            'afiLogout' => is_string($afiLogout) ? $afiLogout : null,
        ], 'blank', $status);
    }
}
