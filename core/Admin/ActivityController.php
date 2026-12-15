<?php

declare(strict_types=1);

namespace TwitchController\Core\Admin;

use TwitchController\Core\App;
use TwitchController\Core\Http\Request;
use TwitchController\Core\Http\Response;
use TwitchController\Core\Obs\Badges;
use Throwable;

/**
 * Konto > Aktivitaeten
 *
 * Nicht die Liste selbst - die liegt unter /aktivitaeten und ist als
 * eigenes Fenster oder Browser-Dock in OBS gedacht. Hier wird sie
 * eingestellt: Farben der Badges, Takt zum Nachladen, Voreinstellung
 * fuer die kompakte Ansicht, und der Link zum Kopieren.
 */
final class ActivityController
{
    public function __construct(private readonly App $app)
    {
    }

    public function show(Request $request): Response
    {
        $badges = new Badges($this->app);

        return Response::html($this->app->view->render('account/activities', [
            'title'     => translate('nav.activity_title'),
            'active'    => 'account/activities',
            'badges'    => $badges->resolved(),
            'presets'   => $badges->catalog(),
            // Mit Token: ein Dock oder eine Quelle in OBS vergisst die
            // Anmeldung gern, siehe Auth::obsToken().
            'feedUrl'   => $this->app->url('/obs') . '?token=' . rawurlencode(
                $this->app->auth->obsToken((string) ($this->app->auth->user()['twitch_id'] ?? ''))
            ),
            'canManage' => $this->app->auth->can('Account.Activity.Manage'),
            'csrf'      => $this->app->auth->csrfToken(),
            'notice'    => $request->get('notice'),
            'error'     => $request->get('error'),
        ]));
    }

    public function save(Request $request): Response
    {
        if (!$this->app->auth->checkCsrf($request->input('csrf'))) {
            return $this->back(null, translate('common.error.form_expired'));
        }

        if (!$this->app->auth->can('Account.Activity.Manage')) {
            return $this->back(null, translate('common.error.no_permission'));
        }

        try {
            if ($request->input('action') === 'reset') {
                (new Badges($this->app))->reset();

                return $this->back(translate('account.activity.colors_reset'));
            }

            $saved = (new Badges($this->app))->save($request->post);

            return $this->back(translate('account.activity.colors_saved', ['count' => $saved]));
        } catch (Throwable $e) {
            return $this->back(null, $e->getMessage());
        }
    }

    private function back(?string $notice = null, ?string $error = null): Response
    {
        $query = [];
        if ($notice !== null) {
            $query['notice'] = $notice;
        }
        if ($error !== null) {
            $query['error'] = $error;
        }

        return Response::redirect(
            $this->app->url('/account/activities') . ($query === [] ? '' : '?' . http_build_query($query))
        );
    }
}
