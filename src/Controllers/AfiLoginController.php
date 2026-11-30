<?php
declare(strict_types=1);

namespace Cosmo\Controllers;

use Cosmo\Core\HttpException;
use Cosmo\Core\Session;
use Cosmo\Services\AfiLogin;

/**
 * AFI Login (login.aficat.com): cuentas del personal y de los clientes, a qué pueden entrar y las aplicaciones
 * (clientes OAuth) que usan el login. Todo pasa por la API de administración del login.
 * Las contraseñas provisionales y los secretos de cliente solo se enseñan una vez, en la respuesta.
 */
final class AfiLoginController extends Controller
{
    private const ROLES = ['admin', 'editor', 'viewer'];

    public function index(): void
    {
        $afi = $this->afi();
        $error = null;
        $accounts = $clients = [];
        $status = null;
        if ($afi->configured()) {
            try {
                $status = $afi->status();
                $accounts = $afi->accounts();
                $clients = $afi->clients();
            } catch (\RuntimeException $e) {
                $error = $e->getMessage();
            }
        }
        $tab = $this->str('tab') === 'clients' ? 'clients' : 'accounts';
        $q = mb_strtolower($this->str('q'));
        if ($q !== '') {
            $accounts = array_values(array_filter($accounts, static fn ($a) => str_contains(mb_strtolower($a['name'] . ' ' . $a['email'] . ' ' . ($a['contact_email'] ?? '')), $q)));
        }
        $this->render('afi/index', [
            'title' => 'AFI Login',
            'icon' => 'key-round',
            'configured' => $afi->configured(),
            'loginUrl' => $afi->url(),
            'error' => $error,
            'status' => $status,
            'accounts' => $accounts,
            'clients' => $clients,
            'installations' => $this->installationNames(),
            'tab' => $tab,
            'q' => $this->str('q'),
        ]);
    }

    // ---------------------------------------------------------------- cuentas

    public function account(): void
    {
        $sub = $this->sub();
        $afi = $this->afi();
        try {
            $data = $afi->account($sub);
            $clients = $afi->clients();
        } catch (\RuntimeException $e) {
            throw new HttpException(502, $e->getMessage());
        }
        $this->render('afi/account', [
            'title' => $data['account']['name'],
            'icon' => 'user',
            'breadcrumbs' => [['AFI Login', $this->app->url('afi')], [$data['account']['name'], null]],
            'account' => $data['account'],
            'grants' => $data['grants'],
            'sessions' => $data['sessions'],
            'audit' => $data['audit'],
            'clients' => array_column($clients, null, 'client_id'),
            'apps' => $this->appNames(),
            'roles' => self::ROLES,
            'loginUrl' => $afi->url(),
        ]);
    }

    public function accountEdit(): void
    {
        $account = null;
        if ($this->str('sub') !== '') {
            try {
                $account = $this->afi()->account($this->sub())['account'];
            } catch (\RuntimeException $e) {
                throw new HttpException(502, $e->getMessage());
            }
        }
        $this->renderAccountForm($account, $account ?? ['type' => 'client'], []);
    }

    public function accountSave(): void
    {
        $this->requirePost();
        $afi = $this->afi();
        $sub = $this->str('sub');
        $values = [
            'name' => $this->str('name'),
            'contact_email' => $this->str('contact_email'),
            'type' => $this->str('type') === 'staff' ? 'staff' : 'client',
            'notes' => $this->str('notes'),
        ];
        $errors = [];
        if ($values['name'] === '') {
            $errors['name'] = 'Falta el nombre';
        }
        if ($values['contact_email'] !== '' && !filter_var($values['contact_email'], FILTER_VALIDATE_EMAIL)) {
            $errors['contact_email'] = 'No es un email válido';
        }
        $actor = 'cosmo:' . $this->user()->username;

        if ($sub === '') {
            $email = mb_strtolower($this->str('email'));
            if ($email !== '' && !str_contains($email, '@')) {
                $email .= '@' . ($values['type'] === 'client' ? $afi->clientDomain() : 'aficat.com');
            }
            $values['email'] = $email;
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = 'No es un email válido';
            }
            if ($errors) {
                $this->renderAccountForm(null, $values, $errors, 422);
                return;
            }
            try {
                $res = $afi->createAccount(array_filter($values, static fn ($v) => $v !== ''), $actor);
            } catch (\RuntimeException $e) {
                $this->renderAccountForm(null, $values, ['email' => $e->getMessage()], 422);
                return;
            }
            $this->log('afi.account.create', $res['account']['email']);
            $this->renderSecret('Cuenta creada', $res['account'], 'Contraseña provisional', $res['password'],
                'Pásasela por un canal seguro. Al entrar la primera vez tendrá que cambiarla' . ($res['account']['totp_required'] ? ' y activar la verificación en dos pasos.' : '.'));
            return;
        }

        $sub = $this->sub();
        if ($errors) {
            $this->renderAccountForm(['sub' => $sub, 'email' => $this->str('email')], $values, $errors, 422);
            return;
        }
        try {
            $res = $afi->updateAccount($sub, $values, $actor);
        } catch (\RuntimeException $e) {
            $this->renderAccountForm(['sub' => $sub, 'email' => $this->str('email')], $values, ['name' => $e->getMessage()], 422);
            return;
        }
        $this->log('afi.account.update', $res['account']['email']);
        Session::flash('success', 'Cuenta guardada');
        $this->app->redirect($this->app->url('afi-account', ['sub' => $sub]));
    }

    /** POST action: password | reset-otp | unlock | logout | enable | disable | delete */
    public function accountAction(): void
    {
        $this->requirePost();
        $sub = $this->sub();
        $afi = $this->afi();
        $action = $this->str('action');
        $actor = 'cosmo:' . $this->user()->username;
        $email = $this->str('email');
        $back = $this->app->url('afi-account', ['sub' => $sub]);
        try {
            switch ($action) {
                case 'password':
                    $res = $afi->accountAction($sub, 'password', $actor);
                    $this->log('afi.account.password', $email);
                    $account = $afi->account($sub)['account'];
                    $this->renderSecret('Contraseña restablecida', $account, 'Contraseña provisional', $res['password'],
                        'Se han cerrado sus sesiones. Al entrar tendrá que cambiarla.');
                    return;
                case 'reset-otp':
                case 'unlock':
                case 'logout':
                    $res = $afi->accountAction($sub, $action, $actor);
                    $this->log('afi.account.' . $action, $email);
                    Session::flash('success', match ($action) {
                        'reset-otp' => 'Verificación en dos pasos quitada: la volverá a configurar al entrar (si es obligatoria) o desde su cuenta.',
                        'unlock' => 'Cuenta desbloqueada',
                        default => 'Sesiones cerradas: ' . (int) ($res['closed'] ?? 0),
                    });
                    break;
                case 'enable':
                case 'disable':
                    $afi->updateAccount($sub, ['active' => $action === 'enable'], $actor);
                    $this->log('afi.account.' . $action, $email);
                    Session::flash('success', $action === 'enable' ? 'Cuenta activada' : 'Cuenta desactivada: ya no puede entrar y se han cerrado sus sesiones');
                    break;
                case 'delete':
                    $afi->deleteAccount($sub, $actor);
                    $this->log('afi.account.delete', $email);
                    Session::flash('success', 'Cuenta ' . $email . ' eliminada');
                    $this->app->redirect($this->app->url('afi'));
                    // no break: redirect() no vuelve
                default:
                    throw new HttpException(400, 'Acción desconocida');
            }
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
        }
        $this->app->redirect($back);
    }

    /** POST target (client:ID | app:nombre | app:*) y role */
    public function grantSave(): void
    {
        $this->requirePost();
        $sub = $this->sub();
        [$clientId, $app] = $this->target();
        $role = $this->str('role');
        if (!preg_match('/^[a-z0-9_-]{1,32}$/', $role)) {
            Session::flash('error', 'Rol no válido');
            $this->app->redirect($this->app->url('afi-account', ['sub' => $sub]));
        }
        try {
            $this->afi()->grant($sub, $clientId, $app, $role, 'cosmo:' . $this->user()->username);
            $this->log('afi.grant', $this->str('email'), ($clientId ?? 'app ' . $app) . ' · ' . $role);
            Session::flash('success', 'Acceso dado');
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
        }
        $this->app->redirect($this->app->url('afi-account', ['sub' => $sub]));
    }

    public function grantDelete(): void
    {
        $this->requirePost();
        $sub = $this->sub();
        [$clientId, $app] = $this->target();
        try {
            $this->afi()->revoke($sub, $clientId, $app, 'cosmo:' . $this->user()->username);
            $this->log('afi.revoke', $this->str('email'), $clientId ?? 'app ' . $app);
            Session::flash('success', 'Acceso quitado');
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
        }
        $this->app->redirect($this->app->url('afi-account', ['sub' => $sub]));
    }

    // ---------------------------------------------------------------- clientes (aplicaciones)

    /** Alta de un cliente, en general o para una instalación (?install=id). */
    public function clientEdit(): void
    {
        $values = ['app' => 'neutron', 'redirect_uris' => '', 'post_logout_uris' => '', 'home_url' => '', 'name' => '', 'cosmo_id' => ''];
        $installId = $this->str('install');
        if ($installId !== '') {
            $inst = $this->app->installations()->get($installId) ?? throw new HttpException(404, 'Esa instalación no existe');
            $values = $this->defaultsFor($inst);
        }
        $this->renderClientForm($values, []);
    }

    public function clientSave(): void
    {
        $this->requirePost();
        $lines = static fn (string $v): array => array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $v) ?: [])));
        $values = [
            'name' => $this->str('name'),
            'app' => $this->str('app'),
            'redirect_uris' => $this->str('redirect_uris'),
            'post_logout_uris' => $this->str('post_logout_uris'),
            'home_url' => $this->str('home_url'),
            'cosmo_id' => $this->str('cosmo_id'),
        ];
        $inst = $values['cosmo_id'] !== '' ? $this->app->installations()->get($values['cosmo_id']) : null;
        try {
            $res = $this->afi()->createClient(array_filter([
                'name' => $values['name'],
                'app' => $values['app'],
                'redirect_uris' => $lines($values['redirect_uris']),
                'post_logout_uris' => $lines($values['post_logout_uris']),
                'home_url' => $values['home_url'],
                'cosmo_id' => $inst !== null ? $inst['id'] : null,
            ], static fn ($v) => $v !== null && $v !== ''), 'cosmo:' . $this->user()->username);
        } catch (\RuntimeException $e) {
            $this->renderClientForm($values, ['form' => $e->getMessage()], 422);
            return;
        }
        $this->app->activity()->log($this->user()->username, 'afi.client.create', $inst['id'] ?? null, true, $res['client']['name'] . ' · ' . $res['client']['client_id']);
        $this->renderClientSecret('Aplicación dada de alta en AFI Login', $res, $inst);
    }

    /** POST action: rotate | enable | disable | delete */
    public function clientAction(): void
    {
        $this->requirePost();
        $clientId = $this->str('client_id');
        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $clientId)) {
            throw new HttpException(400);
        }
        $afi = $this->afi();
        $actor = 'cosmo:' . $this->user()->username;
        $action = $this->str('action');
        $back = $this->str('back') === 'install' && $this->str('install') !== ''
            ? $this->app->url('install', ['id' => $this->str('install')])
            : $this->app->url('afi', ['tab' => 'clients']);
        try {
            $client = $afi->client($clientId)['client'];
            $inst = !empty($client['cosmo_id']) ? $this->app->installations()->get($client['cosmo_id']) : null;
            switch ($action) {
                case 'rotate':
                    $res = $afi->rotateClient($clientId, $actor);
                    $this->app->activity()->log($this->user()->username, 'afi.client.rotate', $inst['id'] ?? null, true, $client['name']);
                    $this->renderClientSecret('Secreto nuevo', $res, $inst, 'El secreto anterior ya no vale: hasta que pongas este en la aplicación, «Entrar con AFI» fallará allí.');
                    return;
                case 'enable':
                case 'disable':
                    $afi->updateClient($clientId, ['active' => $action === 'enable'], $actor);
                    Session::flash('success', $action === 'enable' ? 'Aplicación activada en AFI Login' : 'Aplicación desactivada: «Entrar con AFI» deja de funcionar allí');
                    break;
                case 'delete':
                    $afi->deleteClient($clientId, $actor);
                    Session::flash('success', 'Aplicación «' . $client['name'] . '» quitada de AFI Login (con sus accesos)');
                    break;
                default:
                    throw new HttpException(400, 'Acción desconocida');
            }
            $this->app->activity()->log($this->user()->username, 'afi.client.' . $action, $inst['id'] ?? null, true, $client['name']);
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
        }
        $this->app->redirect($back);
    }

    // ---------------------------------------------------------------- utilidades

    private function afi(): AfiLogin
    {
        return $this->app->afiLogin();
    }

    private function sub(): string
    {
        $sub = $this->str('sub');
        return preg_match('/^[a-f0-9]{32}$/', $sub) ? $sub : throw new HttpException(404, 'Esa cuenta no existe');
    }

    /** @return array{0: ?string, 1: ?string} [client_id, app] */
    private function target(): array
    {
        $t = $this->str('target');
        if (preg_match('/^client:([A-Za-z0-9._-]{3,64})$/', $t, $m)) {
            return [$m[1], null];
        }
        if (preg_match('/^app:([a-z0-9_-]{1,32}|\*)$/', $t, $m)) {
            return [null, $m[1]];
        }
        throw new HttpException(400, 'Elige a qué da acceso');
    }

    /** Valores propuestos para dar de alta una instalación: nombre, app y URL de vuelta según la aplicación */
    private function defaultsFor(array $inst): array
    {
        $base = rtrim((string) $inst['url'], '/');
        $path = $this->afi()->callbackPath((string) $inst['app']);
        return [
            'name' => (string) $inst['name'],
            'app' => (string) $inst['app'],
            'redirect_uris' => $path !== null ? $base . $path : '',
            'post_logout_uris' => $base . '/',
            'home_url' => $base . '/',
            'cosmo_id' => (string) $inst['id'],
        ];
    }

    /** @return array<string,string> id => nombre de las instalaciones (para enlazar los clientes) */
    private function installationNames(): array
    {
        $out = [];
        foreach ($this->app->installations()->all() as $i) {
            $out[$i['id']] = $i['name'];
        }
        return $out;
    }

    /** @return array<string,string> */
    private function appNames(): array
    {
        $out = [];
        foreach ($this->app->apps()->all() as $id => $a) {
            $out[$id] = $a['name'];
        }
        return $out + ['cosmo' => 'Cosmo', 'asteroid' => 'Asteroid', 'pulsar' => 'Pulsar', 'stellar' => 'Stellar'];
    }

    private function log(string $action, string $email, string $detail = ''): void
    {
        $this->app->activity()->log($this->user()->username, $action, null, true, trim($email . ($detail !== '' ? ' · ' . $detail : '')));
    }

    private function renderAccountForm(?array $account, array $values, array $errors, int $status = 200): void
    {
        $this->render('afi/account_form', [
            'title' => $account ? 'Editar cuenta' : 'Nueva cuenta',
            'icon' => 'user',
            'breadcrumbs' => array_filter([['AFI Login', $this->app->url('afi')], $account ? [$values['name'] ?? $account['email'], $this->app->url('afi-account', ['sub' => $account['sub']])] : null, [$account ? 'Editar' : 'Nueva cuenta', null]]),
            'account' => $account,
            'values' => $values,
            'errors' => $errors,
            'clientDomain' => $this->afi()->clientDomain(),
        ], 'layout', $status);
    }

    private function renderClientForm(array $values, array $errors, int $status = 200): void
    {
        $this->render('afi/client_form', [
            'title' => 'Nueva aplicación en AFI Login',
            'icon' => 'key-round',
            'breadcrumbs' => [['AFI Login', $this->app->url('afi', ['tab' => 'clients'])], ['Nueva aplicación', null]],
            'values' => $values,
            'errors' => $errors,
            'apps' => $this->appNames(),
            'installations' => $this->installationNames(),
        ], 'layout', $status);
    }

    private function renderSecret(string $heading, array $account, string $label, string $secret, string $help): void
    {
        $this->render('afi/secret', [
            'title' => $heading,
            'icon' => 'key-round',
            'breadcrumbs' => [['AFI Login', $this->app->url('afi')], [$account['name'], $this->app->url('afi-account', ['sub' => $account['sub']])], [$heading, null]],
            'account' => $account,
            'label' => $label,
            'secret' => $secret,
            'help' => $help,
            'loginUrl' => $this->afi()->url(),
        ]);
    }

    private function renderClientSecret(string $heading, array $res, ?array $inst, string $warning = ''): void
    {
        $c = $res['client'];
        $snippet = "'afi_login' => [\n"
            . "    'issuer' => " . var_export($res['issuer'], true) . ",\n"
            . "    'client_id' => " . var_export($c['client_id'], true) . ",\n"
            . "    'client_secret' => " . var_export($res['client_secret'], true) . ",\n"
            . "    'redirect_uri' => " . var_export($c['redirect_uris'][0] ?? '', true) . ",\n"
            . "],";
        $this->render('afi/client_secret', [
            'title' => $heading,
            'icon' => 'key-round',
            'breadcrumbs' => [['AFI Login', $this->app->url('afi', ['tab' => 'clients'])], [$c['name'], null]],
            'client' => $c,
            'inst' => $inst,
            'snippet' => $snippet,
            'warning' => $warning,
        ]);
    }
}
