<?php
/** What the pages of the settings are written with. The looks are those of the kit, see dashboard/app/kit. */

function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES);
}

/** A moment in the time of the reader: settings.js writes it over. */
function when(mixed $time, bool $day = false): string
{
    $at = new DateTimeImmutable((string) $time);
    return '<time datetime="' . $at->format('c') . '"' . ($day ? ' data-day="1"' : '') . '>' . $at->format('Y-m-d') . '</time>';
}

/** One thing with one line under it, and what can be done with it. The parts are HTML. */
function line(string $title, string $sub, string $right = ''): string
{
    return '<div class="sn-row"><div class="sn-row__main"><div class="sn-row__title">' . $title . '</div><div class="sn-row__sub sn-row__sub--wrap">' . $sub . '</div></div>' . $right . '</div>';
}

/** A form of one button. With a question it is sent only by the answer to it, so without the script it is not sent at all. */
function button(string $to, string $label, string $ask = '', string $note = '', string $go = '', bool $mild = false): string
{
    return '<form method="post" action="' . e($to) . '"' . ($ask === '' ? '' : ask($ask, $note, $go ?: $label, $mild)) . '>' . csrf_field() . '<button class="sn-btn sn-btn--ghost">' . e($label) . '</button></form>';
}

function ask(string $question, string $note, string $go, bool $mild = false): string
{
    return ' onsubmit="return false" data-ask="' . e($question) . '" data-note="' . e($note) . '" data-go="' . e($go) . '"' . ($mild ? ' data-mild' : '');
}

/** Text to be copied. */
function code(string $id, string $text): string
{
    return '<div class="st-copy"><pre id="' . e($id) . '">' . e($text) . '</pre><button type="button" class="sn-btn sn-btn--ghost" data-copy="' . e($id) . '">Copy</button></div>';
}
