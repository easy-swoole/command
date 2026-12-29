<?php

declare(strict_types=1);

namespace EasySwoole\Command\Console\Live;

use EasySwoole\Command\Console\Text;
use EasySwoole\Command\Console\View\TableView;
use EasySwoole\Command\Console\View\ViewInterface;

/** 管理刷新期限、快照与可见范围，不读写终端或创建业务依赖。 */
final class LiveState
{
    private float $nextRefresh = 0;
    /** @var list<string>|ViewInterface 文本仅在更新快照时清理、分行。 */
    private array|ViewInterface $view = [];
    private int $offset = 0;
    private ?array $lastFrameKey = null;
    private bool $stopped = false;

    public function __construct(private readonly float $interval)
    {
        if (!is_finite($interval) || $interval <= 0) {
            throw new \InvalidArgumentException('refresh interval must be positive');
        }
    }

    public function stopped(): bool { return $this->stopped; }
    public function due(float $now): bool { return !$this->stopped && $now >= $this->nextRefresh; }

    /** 以业务回调完成时间安排下次刷新，避免慢查询结束后立即补跑积压刷新。 */
    public function update(mixed $view, float $now): void
    {
        if ($view === false) {
            $this->stopped = true;
            return;
        }
        if (!is_string($view) && !$view instanceof ViewInterface) {
            throw new \UnexpectedValueException('live callback must return text, a view, or false');
        }
        $sameKind = (is_string($view) && is_array($this->view))
            || ($view instanceof TableView && $this->view instanceof TableView);
        $this->view = is_string($view) ? Text::liveLines($view) : $view;
        if (!$sameKind || $this->total() === 0) { $this->offset = 0; }
        $this->nextRefresh = $now + $this->interval;
        $this->lastFrameKey = null;
    }

    private function total(): int
    {
        return match (true) {
            is_array($this->view) => count($this->view),
            $this->view instanceof TableView => $this->view->rowCount(),
            default => 0,
        };
    }

    /** @internal 仅按快照判断，避免旧窗口尺寸影响缩放后的首次导航。 */
    public function supportsNavigation(): bool { return $this->total() > 1; }

    /** 按当前高度校正起始行；暂时没有可见行时保留位置。 */
    private function viewport(int $height): array
    {
        $total = $this->total();
        $size = max(0, $height - ($this->view instanceof TableView ? 4 : 3));
        if ($size > 0) {
            $this->offset = min($this->offset, max(0, $total - $size));
        }
        return [$total, $size];
    }

    /** 仅移动当前快照的起始行，不改变刷新期限。 */
    public function handleKey(string $key, int $height): void
    {
        [$total, $size] = $this->viewport($height);
        if ($size === 0 || $total <= $size) { return; }
        $last = $total - $size;
        $next = match ($key) {
            'up' => $this->offset - 1,
            'down' => $this->offset + 1,
            'pageUp' => $this->offset - $size,
            'pageDown' => $this->offset + $size,
            'home' => 0,
            'end' => $last,
            default => $this->offset,
        };
        $this->offset = max(0, min($last, $next));
    }

    /** 数据、尺寸或起始行变化才返回新帧。第二行原有的空白仅在溢出时显示导航。 */
    public function frame(int $height, int $width): ?string
    {
        if ($this->stopped) { return null; }
        [$total, $size] = $this->viewport($height);
        $key = [$height, $width, $this->offset];
        if ($this->lastFrameKey === $key) { return null; }

        $columns = max(0, $width - 1);
        $rows = max(0, $height - 3);
        $hint = $this->navigationHint($total, $size);
        if ($this->view instanceof TableView) {
            $table = $total > $size ? $this->view->slice($this->offset, $size) : $this->view;
            $text = $table->render($columns, $rows);
        } elseif (is_array($this->view)) {
            $text = implode("\n", array_slice($this->view, $this->offset, $size));
        } else {
            // 第三方视图仍自行控制布局，沿用原有最小高度。
            $text = $this->view->render($columns, max(1, $rows));
        }
        $this->lastFrameKey = $key;
        return 'Refreshing every ' . $this->interval . "s | q/Esc/Ctrl+C to exit\n{$hint}\n" . $text;
    }

    private function navigationHint(int $total, int $size): string
    {
        if ($total <= $size) { return ''; }
        if ($size === 0) { return 'Terminal too small'; }
        $unit = $this->view instanceof TableView ? 'Rows' : 'Lines';
        $first = $this->offset + 1;
        $last = $this->offset + $size;
        return "{$unit} {$first}-{$last}/{$total} | ↑↓ Scroll | PgUp/PgDn | Home/End";
    }

    public function waitTime(float $now): float
    {
        return min(.1, max(0, $this->nextRefresh - $now));
    }
}
