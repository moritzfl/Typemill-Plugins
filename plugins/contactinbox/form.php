<?php

$name = $de ? 'Ihr Name' : 'Your name';
$email = $de ? 'Ihre E-Mail-Adresse' : 'Your email address';
$message = $de ? 'Nachricht' : 'Message';
$send = $de ? 'Nachricht senden' : 'Send message';
$busy = $de ? 'Nachricht wird gespeichert …' : 'Saving your message…';
$failure = $de ? 'Keine Bestätigung erhalten. Bitte versuchen Sie es mit demselben Text erneut.'
    : 'No confirmation received. Please retry with the same text.';
$notice = $de ? 'Wir speichern Ihre Nachricht und Ihre Kontaktdaten, um Ihre Anfrage zu beantworten.'
    : 'We store your message and contact details so we can respond to your request.';

return <<<HTML
<form class="ci-form" action="$action" method="post" data-busy="$busy" data-failure="$failure">
    <fieldset>
        <input type="hidden" name="target" value="$target">
        <input type="hidden" name="token" value="$token">
        <label hidden>Leave empty<input type="text" name="website" autocomplete="off" tabindex="-1"></label>
        <label>$name<input required name="user_name" autocomplete="name" maxlength="120"></label>
        <label>$email<input required name="user_email" type="email" autocomplete="email" maxlength="254"></label>
        <label>$message<textarea required name="user_message" rows="6" maxlength="5000"></textarea></label>
        <small>$notice</small>
        <button type="submit">$send</button>
    </fieldset>
    <div role="status" tabindex="-1"></div>
</form>
HTML;
