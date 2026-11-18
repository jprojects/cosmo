<?php
declare(strict_types=1);

namespace Cosmo\Controllers;

/** Software de AFI: accesos directos a las herramientas internas (config 'software'). */
final class SoftwareController extends Controller
{
    public function index(): void
    {
        $items = [];
        foreach ((array) ($this->app->config['software'] ?? []) as $s) {
            $url = is_array($s) ? (string) ($s['url'] ?? '') : '';
            if (!preg_match('~^https?://~i', $url)) {
                continue;
            }
            $items[] = [
                'name' => (string) ($s['name'] ?? parse_url($url, PHP_URL_HOST)),
                'url' => $url,
                'host' => (string) parse_url($url, PHP_URL_HOST),
                'description' => (string) ($s['description'] ?? ''),
                'icon' => (string) ($s['icon'] ?? 'external-link'),
            ];
        }
        $this->render('software', ['title' => 'Software', 'icon' => 'layout-grid', 'subtitle' => 'Herramientas internas de AFI', 'items' => $items]);
    }
}
