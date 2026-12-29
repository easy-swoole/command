<?php

declare(strict_types=1);

use EasySwoole\Command\Console\Live\LiveState;
use EasySwoole\Command\Console\View\TableView;
use EasySwoole\Command\Console\View\ViewInterface;

test('live state separates deadlines resizing and stopping', function () {
    $state = new LiveState(2);
    same(true, $state->due(0));
    $state->update('snapshot', 10);
    same(false, $state->due(11));
    same(true, $state->due(12));
    same(.1, $state->waitTime(11));
    same(0.0, $state->waitTime(13));
    same(true, str_contains($state->frame(24, 80), 'snapshot'));
    same(null, $state->frame(24, 80));
    same(true, str_contains($state->frame(20, 60), 'snapshot'));
    $state->update('next', 12);
    same(true, str_contains($state->frame(20, 60), 'next'));
    $state->update(false, 14);
    same(true, $state->stopped());
    same(null, $state->frame(20, 60));
    same(false, $state->due(20));
});

test('live invalid snapshot fails explicitly', function () {
    raises(fn () => (new LiveState(1))->update([], 0), UnexpectedValueException::class);
});

test('live resize reuses data snapshot without querying again', function () {
    $terminal = new class extends FakeTerminal {
        public int $reads = 0;
        public int $waits = 0;
        public function dimensions(): array { return ++$this->reads < 3 ? [24, 80] : [20, 50]; }
        public function wait(float $seconds): bool { $this->time += $seconds; return ++$this->waits === 3; }
        public function key(): ?string { return 'q'; }
    };
    $queries = 0;
    console($terminal)->live(function () use (&$queries) { ++$queries; return 'snapshot'; }, 60);
    same(1, $queries);
    $frames = array_filter($terminal->frames, static fn ($frame) => str_contains($frame, 'snapshot'));
    same(2, count($frames));
});

test('live text uses logical lines and only navigates on overflow', function () {
    $state = new LiveState(2);
    $state->update("A\r\nB\r\n", 0);
    same("Refreshing every 2s | q/Esc/Ctrl+C to exit\n\nA\nB", $state->frame(5, 80));
    $state->handleKey('down', 5);
    same(null, $state->frame(5, 80));

    $state->update("A\nB\n\n", 2);
    same(true, str_contains($state->frame(5, 80), 'Lines 1-2/3'));
    foreach (['up', 'home', 'pageUp', 'ignore', 'left'] as $key) {
        $state->handleKey($key, 5);
        same(null, $state->frame(5, 80));
    }
    $state->handleKey('pageDown', 5);
    $frame = $state->frame(5, 80);
    same(true, str_contains($frame, 'Lines 2-3/3'));
    same(true, str_ends_with($frame, "\nB\n"));
    $state->handleKey('down', 5);
    same(null, $state->frame(5, 80));
    same(false, $state->due(3.99));
    same(true, $state->due(4));
});

test('live table keeps its header and fills the last screen', function () {
    $state = new LiveState(2);
    $state->update(new TableView(['ID'], array_chunk(range(1, 64), 1)), 0);
    foreach ([['home', 1], ['pageDown', 21], ['pageDown', 41], ['pageDown', 45],
              ['pageUp', 25], ['up', 24], ['down', 25], ['end', 45], ['home', 1]] as [$key, $first]) {
        $state->handleKey($key, 24);
        $frame = $state->frame(24, 80);
        $last = $first + 19;
        same(true, str_contains($frame, "Rows {$first}-{$last}/64"));
        same("ID\n" . implode("\n", range($first, $last)), explode("\n", $frame, 3)[2]);
    }
});

test('live table clamps on refresh and resize and preserves position at zero capacity', function () {
    $state = new LiveState(2);
    $table = fn (int $count) => new TableView(['ID'], array_chunk(range(1, $count), 1));
    $state->update($table(64), 0);
    $state->frame(24, 80);
    $state->handleKey('end', 24);
    $state->update($table(80), 2);
    same(true, str_contains($state->frame(24, 80), 'Rows 45-64/80'));
    same(true, str_contains($state->frame(4, 80), "Terminal too small\nID"));
    $state->handleKey('home', 4);
    same(null, $state->frame(4, 80));
    same(true, str_contains($state->frame(24, 80), 'Rows 45-64/80'));
    $state->update($table(50), 4);
    same(true, str_contains($state->frame(24, 80), 'Rows 31-50/50'));
    same(true, str_contains($state->frame(34, 80), 'Rows 21-50/50'));
    same(true, str_contains($state->frame(54, 80), "\n\nID\n1\n"));
    same(true, str_contains($state->frame(53, 80), 'Rows 1-49/50'));
    $state->handleKey('end', 53);
    $state->update(new TableView(['ID'], []), 6);
    same(true, str_ends_with($state->frame(4, 80), "\n\nID"));
    $state->update($table(64), 8);
    same(true, str_contains($state->frame(24, 80), 'Rows 1-20/64'));
});

test('live snapshot changes reset position and custom views keep their render contract', function () {
    $custom = new class implements ViewInterface {
        public array $calls = [];
        public function render(int $width, int $height): string {
            $this->calls[] = [$width, $height];
            return "custom\nview";
        }
    };
    $state = new LiveState(2);
    $text = implode("\n", range(1, 10));
    $state->update($text, 0);
    $state->frame(6, 80);
    $state->handleKey('end', 6);
    $state->update(new TableView(['ID'], array_chunk(range(1, 10), 1)), 2);
    same(true, str_contains($state->frame(6, 80), 'Rows 1-2/10'));
    $state->handleKey('end', 6);
    $state->update($text, 4);
    same(true, str_contains($state->frame(6, 80), 'Lines 1-3/10'));
    $state->handleKey('end', 6);
    $state->update($custom, 6);
    same(true, str_ends_with($state->frame(6, 80), "\n\ncustom\nview"));
    $state->handleKey('pageDown', 6);
    same(null, $state->frame(6, 80));
    $state->frame(2, 50);
    same([[79, 3], [49, 1]], $custom->calls);
    $state->update($text, 8);
    same(true, str_contains($state->frame(6, 80), 'Lines 1-3/10'));
});

test('live keys neither trigger nor postpone a scheduled refresh', function () {
    $terminal = new FakeTerminal();
    $terminal->keys = ['down', 'pageDown', 'up', 'end', 'q'];
    $times = [];
    console($terminal)->live(function () use ($terminal, &$times) {
        $times[] = $terminal->now();
        return implode("\n", range(1, 64));
    }, .25);
    same([0.0, .25], $times);
    $output = implode('', $terminal->frames);
    foreach (['1-21', '2-22', '23-43', '22-42', '44-64'] as $range) {
        same(1, substr_count($output, "Lines {$range}/64"));
    }
    same(['saved'], end($terminal->modes));
});

test('live refresh failure after scrolling restores terminal', function () {
    $terminal = new FakeTerminal();
    $terminal->keys = ['end', 'down', 'q'];
    $queries = 0;
    raises(function () use ($terminal, &$queries) {
        console($terminal)->live(function () use (&$queries) {
            if (++$queries > 1) { throw new RuntimeException('offline'); }
            return implode("\n", range(1, 64));
        }, .2);
    }, RuntimeException::class);
    same(true, str_contains(implode('', $terminal->frames), 'Lines 44-64/64'));
    same(['saved'], end($terminal->modes));
});

test('live page keys use the resized viewport even within the size cache interval', function () {
    $terminal = new class extends FakeTerminal {
        public int $height = 24;
        private int $cached = 24;
        public function dimensions(): array { return [$this->cached, 80]; }
        public function refreshDimensions(): array {
            $this->cached = $this->height;
            return $this->dimensions();
        }
        public function key(): ?string {
            $key = parent::key();
            $this->height = match ($key) {
                'end' => 14, 'pageUp' => 19, 'pageDown' => 9, default => $this->height,
            };
            return $key;
        }
    };
    $terminal->keys = ['end', 'pageUp', 'pageDown', 'q'];
    $queries = 0;
    console($terminal)->live(function () use (&$queries) {
        ++$queries;
        return new TableView(['ID'], array_chunk(range(1, 64), 1));
    }, 60);
    same(1, $queries);
    preg_match_all('/Rows (\d+-\d+)\/64/', implode('', $terminal->frames), $matches);
    same(['1-20', '55-64', '35-49', '40-44'], $matches[1]);
});

test('a key at the refresh deadline moves only the snapshot being displayed', function () {
    $text = implode("\n", range(1, 64));
    $table = new TableView(['ID'], array_chunk(range(1, 64), 1));
    $custom = new class implements ViewInterface {
        public function render(int $width, int $height): string { return 'custom'; }
    };
    foreach ([
        [$text, $table, 'Rows 1-20/64'],
        [$table, $text, 'Lines 1-21/64'],
        [$custom, $text, 'Lines 1-21/64'],
        ['waiting', $text, 'Lines 1-21/64'],
        [$text, $text, 'Lines 22-42/64'],
        [$table, $table, 'Rows 21-40/64'],
    ] as [$before, $after, $range]) {
        $terminal = new FakeTerminal();
        $terminal->keys = ['pageDown', 'q'];
        $queries = 0;
        console($terminal)->live(function () use (&$queries, $before, $after) {
            return ++$queries === 1 ? $before : $after;
        }, .1);
        same(2, $queries);
        $frames = array_filter($terminal->frames, static fn ($frame) => str_contains($frame, 'Refreshing'));
        same(2, count($frames));
        same(true, str_contains(end($frames), $range));
    }
});

test('only navigation on snapshots with multiple rows refreshes dimensions', function () {
    $custom = new class implements ViewInterface {
        public function render(int $width, int $height): string { return "one\ntwo"; }
    };
    foreach ([
        ['', 0], ["one\n", 0], [new TableView(['ID'], []), 0],
        [new TableView(['ID'], [[1]]), 0], [$custom, 0],
        ["one\ntwo", 6], [new TableView(['ID'], [[1], [2]]), 6],
    ] as [$view, $expected]) {
        $terminal = new class extends FakeTerminal {
            public int $reads = 0;
            public function refreshDimensions(): array {
                ++$this->reads;
                return $this->dimensions();
            }
        };
        $terminal->keys = ['up', 'down', 'pageUp', 'pageDown', 'home', 'end', 'ignore', 'left', 'q'];
        console($terminal)->live(static fn () => $view, 60);
        same($expected, $terminal->reads);
    }
});

test('live frame compares the final offset when the window returns to its previous size', function () {
    $state = new LiveState(2);
    $state->update(new TableView(['ID'], array_chunk(range(1, 64), 1)), 0);
    $state->frame(24, 80);
    $state->handleKey('end', 24);
    same(true, str_contains($state->frame(24, 80), 'Rows 45-64/64'));

    // 按键时窗口变大，绘制前恢复原高，起始行已改变。
    $state->handleKey('end', 34);
    same(true, str_contains($state->frame(24, 80), 'Rows 35-54/64'));

    // 按键时窗口变小，恢复原高后仍是刚绘制的末屏。
    $state->handleKey('end', 24);
    same(true, str_contains($state->frame(24, 80), 'Rows 45-64/64'));
    $state->handleKey('end', 14);
    same(null, $state->frame(24, 80));
});
