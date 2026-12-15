<?php
/**
 * Hinweis zum OBS-Token unter einer OBS-Adresse, dazu der Knopf, der
 * einen neuen erzeugt. Steht auf der Overlay- und der
 * Aktivitaeten-Seite - beide zeigen Adressen mit Token.
 *
 * @var callable $e
 * @var callable $url
 * @var \TwitchController\Core\Http\View $view
 * @var string $csrf
 * @var string $back  Wohin es nach dem Erneuern zurueckgeht
 */
?>
<div class="note note-warn">
    <strong><?= $e(translate('obs_token.title')) ?></strong><br>
    <?= $e(translate('obs_token.hint')) ?>
</div>

<div class="row">
    <?= $view->render('_confirm', [
        'label'    => translate('obs_token.rotate'),
        'question' => translate('obs_token.rotate_question'),
        'confirm'  => translate('obs_token.rotate_confirm'),
        'action'   => $url('/account/obs-token'),
        'fields'   => ['csrf' => $csrf, 'back' => $back],
        'danger'   => true,
    ], null) ?>
</div>
