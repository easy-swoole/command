<?php

declare(strict_types=1);

use EasySwoole\Command\Console\Color;
use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Console\Text;
use EasySwoole\Command\Console\Terminal;
use EasySwoole\Command\Console\View\TableView;

test('styled text measures visible unicode cells and resets clipped colors', function () {
    $text = Color::green('中文AB');
    same(6, Text::width($text));
    $clipped = Text::fit($text, 3);
    same('中', Text::clean($clipped, false));
    same(true, str_ends_with($clipped, "\033[0m"));
    same(2, Text::width($clipped));
    same('', Text::fit($text, 0));
    same('中', Text::fit($text, 3, false));
    same('中', Text::clean(Text::fit(Text::fit($text, 5), 3), false));
    same("\033[38;2;1;2;3mx\033[0m", Text::fit("\033[38;2;1;2;3mx", 1));
});

test('text removes terminal commands while retaining only permitted styles', function () {
    $unsafe = "a\033[2Jb\033[Hc\033]0;title\007d\033]8;;https://example.test\033\\e\033]8;;\033\\f\033Ppayload\033\\g";
    same('abcdefg', Text::clean($unsafe));
    same('abcdefg', Text::clean($unsafe, false));
    same('a?b', Text::clean("a\tb"));
    same('a?b', Text::clean("a\nb"));
    same("a\nb", Text::clean("a\nb", multiline: true));
    same("\033[32mx\033[0m", Text::clean("\033[32mx"));
});

test('live frames preserve supported styles without leaking styles to other rows', function () {
    $terminal = new class extends FakeTerminal {
        public function supportsColor(): bool { return true; }
    };
    $terminal->sizes = [[5, 8]];
    $terminal->frame(Color::green('中文ABCD') . "\nnext\033[2J");
    $frame = end($terminal->frames);
    same(true, str_contains($frame, "\033[0;32m"));
    same(false, str_contains($frame, '?[0;32m'));
    same(false, str_contains($frame, "\033[2J"));
    same(true, str_contains($frame, "\033[0m\nnext"));
    $text = Text::clean($frame, false, true);
    foreach (explode("\n", $text) as $line) { same(true, Terminal::width($line) <= 7); }
    $plain = new class extends FakeTerminal { public function supportsColor(): bool { return false; } };
    $plain->frame(Color::green('running'));
    same("\033[H\033[Jrunning", end($plain->frames));
});

test('styled tables retain identical cell alignment and obey narrow viewports', function () {
    $plain = new TableView(['名称', '状态'], [['中文服务名称', 'running']]);
    $colored = new TableView([Color::green('名称'), '状态'], [[Color::red('中文服务名称'), Color::green('running')]]);
    foreach (range(1, 35) as $width) {
        $text = $colored->render($width);
        same($plain->render($width), Text::clean($text, false, true));
        foreach (explode("\n", $text) as $line) { same(true, Terminal::width($line) <= $width); }
    }
});

test('redirected ordinary output strips styles and terminal control payloads', function () {
    $out = fopen('php://temp', 'w+');
    try {
        $console = new Console(output: $out);
        $console->line(Color::green("one\ntwo") . "\033]0;title\007\033[2J");
        rewind($out); same("one\ntwo\n", stream_get_contents($out));
    } finally { fclose($out); }
});


test('ordinary output normalizes CRLF while filtering standalone carriage returns', function () {
    $output = fopen('php://temp', 'w+');
    try {
        (new Console(output: $output))->line("first\r\nsecond\nthird\rfourth");
        rewind($output);
        same("first\nsecond\nthird?fourth" . PHP_EOL, stream_get_contents($output));
    } finally {
        fclose($output);
    }
});

test('empty clipped colored cells do not retain invisible trailing column padding', function () {
    $plain = new TableView(['A', 'B'], [['x', '中']]);
    $colored = new TableView(['A', 'B'], [['x', Color::red('中')]]);
    foreach (range(1, 10) as $width) {
        same($plain->render($width), Text::clean($colored->render($width), false, true));
    }
});


test('trailing whitespace is removed without disturbing long column padding or trailing styles', function () {
    $line = 'short' . str_repeat(' ', 8192) . 'ready';
    same($line, Text::trimEnd($line . " \t"));
    same($line . "\033[0m\033[39m", Text::trimEnd($line . " \033[0m \t\033[39m "));
    same($line . "\033[0m" . 'item', Text::trimEnd($line . "\033[0mitem"));
});

test('prompt uses the same color and control sequence policy as ordinary output', function () {
    $out = fopen('php://temp', 'w+');
    try {
        $terminal = new FakeTerminal(); $terminal->lines = ['answer'];
        $console = console($terminal, output: $out);
        same('answer', $console->prompt(Color::green('Question: ') . "\033[2J"));
        rewind($out); same('Question: ', stream_get_contents($out));
    } finally { fclose($out); }
});


test('multiline frames carry original colors across lines and reset every visible line', function () {
    $terminal = new class extends FakeTerminal { public function supportsColor(): bool { return true; } };
    $terminal->frame(Color::green("one\ntwo"));
    same("\033[H\033[J\033[0;32mone\033[0m\n\033[0;32mtwo\033[0m", end($terminal->frames));
    same("one\ntwo", Text::fitLines(Color::green("one\ntwo"), 20, 2, false));
    same('', Text::fitLines('one', 20, 0));
});

test('multiline clipping respects hidden resets and partial style changes', function () {
    $text = "\033[32m中文ABCDE\033[0m\nplain";
    $lines = explode("\n", Text::fitLines($text, 3, 2));
    same('中', Text::clean($lines[0], false));
    same('pla', $lines[1]);
    $lines = explode("\n", Text::fitLines("\033[32mone\n\033[39mtwo\nthree", 20, 3));
    // 39 已经恢复默认前景色，第三行不再重放失效的绿色及其局部复位。
    same("three\033[0m", $lines[2]);
    same("\033[32mx\033[0m\n\033[32my\033[0m", Text::fitLines("\033[32mx\ny", 20, 2));
});

test('live lines strip multiline controls before counting and preserve intentional blank lines', function () {
    same([], Text::liveLines(''));
    same([''], Text::liveLines("\n"));
    same(['A', '', 'B'], Text::liveLines("A\n\nB\n"));
    same(['AB', 'C'], Text::liveLines("A\033]0;title\nhidden\007B\r\nC\n"));
    same(2, count(Text::liveLines(Color::green("A\nB\n"))));
    same(3, count(Text::liveLines(Color::green("A\nB\n\n"))));
});

test('scrolled styled text matches the corresponding lines of a full frame', function () {
    $state = new EasySwoole\Command\Console\Live\LiveState(2);
    $text = "\033[32mone\n中文ABC\n\033[1mbold\n\033[39mdefault\nlong hidden\033[0m\nplain\nlast";
    $state->update($text, 0);
    foreach ([true, false] as $colors) {
        $all = explode("\n", Text::fitLines($text, 3, 7, $colors));
        $state->handleKey('home', 5);
        for ($i = 0; $i <= 5; ++$i) {
            $frame = $state->frame(5, 4);
            $visible = explode("\n", Text::fitLines($frame, 3, 4, $colors));
            same(array_slice($all, $i, 2), array_slice($visible, 2));
            $state->handleKey('down', 5);
        }
    }
});

test('live snapshots keep independent lines and replace superseded colors', function () {
    $lines = Text::liveLines("\033[31mred\n\033[32mgreen\n\033[33myellow\nnext\n\033[0;34mblue\nlast");
    same("\033[33mnext\033[0m", $lines[3]);
    same("\033[0;34mlast\033[0m", $lines[5]);
    $lines = Text::liveLines("\033[1;3;4;31;45mone\n\033[22;39;24mtwo\nthree\n\033[23;49mfour\nfive\nsix");
    same("\033[3;45mthree\033[0m", $lines[2]);
    same('five', $lines[4]);
});

test('extended colors consume zero components without resetting other attributes', function () {
    foreach (['38;2;0;120;0', '38;5;0', '38:2::0:120:0'] as $color) {
        $lines = Text::liveLines("\033[1;{$color};48;2;255;0;0mfirst\nsecond\n\033[49mthird\nfourth");
        same("\033[1;{$color};48;2;255;0;0msecond\033[0m", $lines[1]);
        same("\033[1;{$color}mfourth\033[0m", $lines[3]);
    }
    $lines = Text::liveLines("\033[1;31;0;4:3;58;5;0mone\ntwo\n\033[4:0;59mthree\nfour\nfive");
    same("\033[0;4:3;58;5;0mtwo\033[0m", $lines[1]);
    same('four', $lines[3]);
});

test('long styled snapshots have bounded frame sizes at the last page', function () {
    $state = new EasySwoole\Command\Console\Live\LiveState(2);
    foreach (['0;31', '31', '39'] as $code) {
        $state->update(str_repeat("\033[{$code}mitem\n", 10000), 0);
        $state->frame(24, 80);
        $state->handleKey('end', 24);
        $frame = $state->frame(24, 80);
        same(true, str_contains($frame, 'Lines 9980-10000/10000'));
        same(true, strlen($frame) < 1024);
        $output = Text::fitLines($frame, 79, 23);
        same(true, strlen($output) < 1024);
        same(21, substr_count($output, 'item'));
        same(false, str_contains(Text::fitLines($frame, 79, 23, false), "\033"));
        $state->handleKey('home', 24);
    }
});

test('only normalized known attributes continue across lines', function () {
    foreach ([
        '00001;00031' => '1;31',
        '038;05;001' => '38;5;1',
        '048;02;000;010;255' => '48;2;0;10;255',
        '038:02::000:010:255' => '38:2::0:10:255',
        '004:03;058:05:001' => '4:3;58:5:1',
        '1;1001;32' => '1;32',
    ] as $input => $normalized) {
        $lines = Text::liveLines("\033[{$input}mfirst\nsecond\nlast");
        same("\033[{$input}mfirst\033[0m", $lines[0]);
        same("\033[{$normalized}msecond\033[0m", $lines[1]);
    }
    foreach (['1000', '4:99', '38;9;1;2', '38;5;256', '38:2::0:300:1', '48;2;1', '31:1'] as $input) {
        $lines = Text::liveLines("\033[{$input}mfirst\nsecond\nlast");
        same("\033[{$input}mfirst\033[0m", $lines[0]);
        same('second', $lines[1]);
    }
});

test('unusual SGR encodings do not multiply snapshot size', function () {
    $unknown = '';
    for ($i = 1000; $i < 3000; ++$i) { $unknown .= "\033[{$i}mx\n"; }
    $zeros = str_repeat('0', 2000);
    $rows = str_repeat("x\n", 2000);
    foreach ([
        $unknown,
        "\033[{$zeros}31m" . $rows,
        "\033[38;9;" . str_repeat('1;', 2000) . "0m" . $rows,
        "\033[38:2::0:{$zeros}12:0m" . $rows,
    ] as $text) {
        $lines = Text::liveLines($text);
        same(2000, count($lines));
        same(true, array_sum(array_map('strlen', $lines)) <= strlen($text) + 32 * count($lines));
        same(true, strlen(end($lines)) <= 32);
    }
});

test('live text strips disabled colors before drawing without changing line boundaries', function () {
    $text = Color::green("中\r文\r\nA\033]0;title\nhidden\007B\n\nlast\n");
    foreach ([false, true] as $colors) {
        $terminal = new class extends FakeTerminal {
            public bool $colors;
            public array $snapshots = [];
            public function supportsColor(): bool { return $this->colors; }
            public function dimensions(): array { return [5, 80]; }
            public function frame(string $text): void { $this->snapshots[] = $text; }
        };
        $terminal->colors = $colors;
        $terminal->keys = ['end', 'q'];
        console($terminal)->live(static fn () => $text, 60);
        same(2, count($terminal->snapshots));
        foreach (["中文\nAB", "\nlast"] as $index => $expected) {
            [, $hint, $body] = explode("\n", $terminal->snapshots[$index], 3);
            same(true, str_starts_with($hint, $index === 0 ? 'Lines 1-2/4' : 'Lines 3-4/4'));
            same($colors, str_contains($body, "\033["));
            same($expected, Text::clean($body, false, true));
        }
    }
});
