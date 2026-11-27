<?php

declare(strict_types=1);

require dirname(__DIR__).'/scripts/acceptance/AdminFormClient.php';

$fields = AdminFormClient::parseFields(<<<'HTML'
<form id="form_element_7_form">
  <input type="hidden" name="ACTIVE" value="N">
  <input type="checkbox" name="ACTIVE" value="Y" checked>
  <input name="NAME" value="A &amp; &quot;B&quot;">
  <textarea name="BIO">Line one
&lt;script&gt;&amp; text</textarea>
  <select name="INHERIT"><option value="Y">Y</option><option value="N" selected>N</option></select>
  <select name="DEFAULT"><option value="first">First</option><option value="second">Second</option></select>
  <input name="disabled" disabled value="ignored">
  <input type="checkbox" name="unchecked" value="ignored">
  <input type="file" name="file">
  <input type="submit" name="save">
  <template><fieldset><input name="template[id]" value="__ROW__"><textarea name="template[title]"></textarea></fieldset></template>
</form>
<input name="outside" value="ignored">
HTML, 7);

$expected = [
    ['ACTIVE', 'N'],
    ['ACTIVE', 'Y'],
    ['NAME', 'A & "B"'],
    ['BIO', "Line one\n<script>& text"],
    ['INHERIT', 'N'],
    ['DEFAULT', 'first'],
];
if ($fields !== $expected) {
    throw new RuntimeException('Successful form controls did not round-trip: '.var_export($fields, true));
}

try {
    AdminFormClient::parseFields('<form id="wrong"></form>', 7);
    throw new RuntimeException('Missing edit form was accepted');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() !== 'Element edit form not found') {
        throw $exception;
    }
}

echo "PASS: admin form preserves text and skips inactive/template controls\n";
