<?php

// Part of tests/unit.php: what is pressed is what was seen.
use Helper\Change;
use Helper\Cleaner;
use Helper\Signs;
use Helper\Tools;

$hidden = ['a return' => "\r", 'zero' => "\0", 'bell' => "\7", 'escape' => "\e", 'delete' => "\x7f", 'next line' => "\u{85}", 'soft hyphen' => "\u{AD}", 'joiner' => "\u{34F}", 'arabic mark' => "\u{61C}", 'hangul' => "\u{115F}", 'hangul 2' => "\u{1160}", 'khmer' => "\u{17B4}", 'khmer 2' => "\u{17B5}",
    'mongolian' => "\u{180B}", 'mongolian 2' => "\u{180E}", 'thin blank' => "\u{2009}", 'zero width' => "\u{200B}", 'left to right' => "\u{200E}", 'right to left' => "\u{200F}", 'line' => "\u{2028}", 'paragraph' => "\u{2029}", 'embedding' => "\u{202B}", 'override' => "\u{202E}", 'narrow blank' => "\u{202F}",
    'isolate' => "\u{2067}", 'word joiner' => "\u{2060}", 'braille' => "\u{2800}", 'wide blank' => "\u{3000}", 'filler' => "\u{3164}", 'variation' => "\u{FE0F}", 'byte order' => "\u{FEFF}", 'half filler' => "\u{FFA0}", 'tag' => "\u{E0041}", 'variation 2' => "\u{E0100}", 'no-break blank' => "\u{A0}"];
foreach ($hidden as $name => $sign) {
    $is("new text with $name", 'no', $no(fn () => $do([$edit(1, 'motd=Hi', "motd=H{$sign}i")])));
    $is("$name, though it stood there before", 'no', $no(fn () => $do([$edit(1, "motd=H{$sign}i", "motd=H{$sign}o")], "motd=H{$sign}i\nx=1\n")));
    $is("a command with $name", 'no', $no(fn () => Tools::command("say H{$sign}i")));
    if (class_exists(Signs::class)) {
        $is("$name is drawn", 3, count(Signs::pieces("H{$sign}i")));
        $is("$name can go", "motd=Hi\nx=1\n", $do([$edit(1, "motd=H{$sign}i", 'motd=Hi')], "motd=H{$sign}i\nx=1\n"));
    }
}
$is('the marks exist', true, class_exists(Signs::class));
if (class_exists(Signs::class)) {
    $is('marks', [['a'], ['CR', true], ['b'], ['U+202E', true], ['c']], Signs::pieces("a\rb\u{202E}c"));
    $is('usual text has none', [["motd=\u{A7}aHi é ب 你 😀"]], Signs::pieces("motd=\u{A7}aHi é ب 你 😀"));
    $is('an empty line', [], Signs::pieces(''));
    $is('bytes that are no text', [['a'], ['0xFF', true], ['b']], Signs::pieces("a\xFFb"));
}
// Tabs at the start of a line are how some files are written: only there, only when the line had them before, and drawn as marks.
$is('a tab where one stood', "{\n\t\"a\": 2\n}", $do([$edit(2, "\t\"a\": 1", "\t\"a\": 2")], "{\n\t\"a\": 1\n}", 'a.json'));
$is('a tab where none stood', 'no', $no(fn () => $do([$edit(1, 'motd=Hi', "\tmotd=Ho")])));
$is('a tab in the middle', 'no', $no(fn () => $do([$edit(1, "a\tb", "a\tc")], "a\tb\nx")));
// Each new line ends as the lines around it do.
$is('mixed line ends', "a=1\r\nb=3\nc=1\n", $do([$edit(2, 'b=2', 'b=3')], "a=1\r\nb=2\nc=1\n"));
$is('mixed line ends, the other way', "a=1\nb=3\r\nb2=1\r\nc=1", $do([$edit(2, 'b=2', "b=3\nb2=1")], "a=1\nb=2\r\nc=1"));
$is('a line after the last', "a=1\r\nb=1\r\nc=1", $do([$edit(2, 'b=1', "b=1\nc=1")], "a=1\r\nb=1"));
