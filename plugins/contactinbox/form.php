<?php

use Plugins\contactinbox\Models\Form;

$label = static fn ($field, $default) => Form::escape($form[$field] !== '' ? $form[$field] : $default);
$email = $label('email', $de ? 'Ihre E-Mail-Adresse' : 'Your email address');
$message = $label('message', $de ? 'Nachricht' : 'Message');
$send = $label('button', $de ? 'Nachricht senden' : 'Send message');
$busy = $de ? 'Nachricht wird gespeichert …' : 'Saving your message…';
$failure = $de ? 'Keine Bestätigung erhalten. Bitte versuchen Sie es mit demselben Text erneut.'
    : 'No confirmation received. Please retry with the same text.';
$notice = nl2br($label('notice', $de ? 'Wir speichern Ihre Nachricht und Ihre Kontaktdaten, um Ihre Anfrage zu beantworten.'
    : 'We store your message and contact details so we can respond to your request.'));
if ($form['policy'] !== '') {
    $notice .= ' <a href="' . Form::escape($form['policy']) . '" target="_blank" rel="noopener noreferrer">'
        . ($de ? 'Datenschutzerklärung' : 'Privacy policy') . '</a>';
}
$consent = $form['consent'] === '' ? '' : '<label class="ci-consent"><input type="checkbox" required name="user_consent" value="yes">'
    . Form::escape($form['consent']) . '</label>';
$optional = $de ? ' (freiwillig)' : ' (optional)';
$field = static function (string $key, string $text, string $mode, string $type, int $max) use ($optional): string {
    if ($mode === 'hidden') { return ''; }
    $attributes = ' name="user_' . $key . '" maxlength="' . $max . '"' . ($mode === 'required' ? ' required' : '');
    if ($key === 'name') { $attributes .= ' autocomplete="name"'; }
    $control = $type === 'textarea' ? '<textarea rows="3"' . $attributes . '></textarea>'
        : '<input type="' . $type . '"' . $attributes . '>';
    return '<label>' . $text . ($mode === 'optional' ? $optional : '') . $control . '</label>';
};
$name = $field('name', $label('name', $de ? 'Ihr Name' : 'Your name'), $form['nameMode'], 'text', 120);
$more = $field('subject', $label('subject', $de ? 'Betreff' : 'Subject'), $form['subjectMode'], 'text', 150);
foreach ($form['extra'] as $index => $item) {
    $more .= $field('extra_' . $index, Form::escape($item['label']), $item['required'] ? 'required' : 'optional',
        $item['type'], $item['type'] === 'textarea' ? 1500 : 254);
}

return <<<HTML
<form class="ci-form" action="$action" method="post" data-busy="$busy" data-failure="$failure">
    <fieldset>
        <input type="hidden" name="target" value="$target">
        <input type="hidden" name="token" value="$token">
        <label hidden>Leave empty<input type="text" name="website" autocomplete="off" tabindex="-1"></label>
        $name
        <label>$email<input required name="user_email" type="email" autocomplete="email" maxlength="254"></label>
        $more
        <label>$message<textarea required name="user_message" rows="6" maxlength="5000"></textarea></label>
        <small>$notice</small>
        $consent
        $challenge
        <button type="submit">$send</button>
    </fieldset>
    <div role="status" tabindex="-1"></div>
</form>
HTML;
