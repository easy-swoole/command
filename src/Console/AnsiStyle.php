<?php

declare(strict_types=1);

namespace EasySwoole\Command\Console;

/** @internal 保存跨行延续的 SGR 属性，行内的原始序列仍由 Text 输出。 */
final class AnsiStyle
{
    /** 局部复位码对应的属性组。 */
    private const CLEAR = [
        10 => 10, 23 => 3, 24 => 4, 25 => 5, 27 => 7, 28 => 8, 29 => 9,
        39 => 38, 49 => 48, 54 => 51, 55 => 53, 59 => 58, 75 => 73,
    ];

    /** 含属性编号和模式编号在内的参数个数。 */
    private const COLOR_LENGTH = [5 => 3, 2 => 5];

    private array $attributes = [];
    private bool $reset = false;

    public function prefix(): string
    {
        if (!$this->attributes) { return ''; }
        return "\033[" . ($this->reset ? '0;' : '') . implode(';', $this->attributes) . 'm';
    }

    /** 只继承可识别的属性，未知序列保留在原行，不复制到后续行。 */
    public function apply(string $sequence): void
    {
        $params = explode(';', substr($sequence, 2, -1));
        $count = count($params);
        for ($i = 0; $i < $count; ++$i) {
            $param = $params[$i];
            $code = (int) $param;
            if (str_contains($param, ':')) {
                $parts = explode(':', $param, 7);
                if ($code === 4 && count($parts) === 2 && $parts[1] !== '' && (int) $parts[1] <= 5) {
                    $style = (int) $parts[1];
                    if ($style === 0) { unset($this->attributes[4]); }
                    else { $this->attributes[4] = "4:{$style}"; }
                } elseif (in_array($code, [38, 48, 58], true)) {
                    $this->color($parts, ':');
                }
                continue;
            }
            if ($code === 0) {
                $this->attributes = [];
                $this->reset = $i + 1 < $count;
                continue;
            }

            // 分号形式的颜色分量可能为 0，必须整体消费。未知模式无法确定后续参数边界。
            if (in_array($code, [38, 48, 58], true)) {
                $length = self::COLOR_LENGTH[(int) ($params[$i + 1] ?? -1)] ?? 0;
                if (!$length || $i + $length > $count) { return; }
                $this->color(array_slice($params, $i, $length), ';');
                $i += $length - 1;
                continue;
            }
            if ($code === 22) {
                unset($this->attributes[1], $this->attributes[2]);
                continue;
            }
            if (isset(self::CLEAR[$code])) {
                unset($this->attributes[self::CLEAR[$code]]);
                continue;
            }

            // 同组只保存最后一个有效编号，去掉原始参数中的前导零。
            $group = match (true) {
                $code >= 30 && $code <= 37, $code >= 90 && $code <= 97 => 38,
                $code >= 40 && $code <= 47, $code >= 100 && $code <= 107 => 48,
                $code >= 11 && $code <= 19 => 10,
                default => match ($code) {
                    1, 2, 3, 4, 5, 7, 8, 9, 51, 53, 73 => $code,
                    20 => 3, 21 => 4, 6 => 5, 52 => 51, 74 => 73,
                    default => null,
                },
            };
            if ($group !== null) { $this->attributes[$group] = (string) $code; }
        }
    }

    /** 索引色和 RGB 分量均为 0–255。冒号形式的 RGB 可带一个颜色空间字段。 */
    private function color(array $parts, string $separator): void
    {
        $mode = (int) $parts[1];
        $space = $separator === ':' && $mode === 2 && count($parts) === 6;
        $length = $space ? 6 : (self::COLOR_LENGTH[$mode] ?? 0);
        if (count($parts) !== $length) { return; }

        foreach ($parts as $index => $part) {
            if ($space && $index === 2 && $part === '') { continue; }
            if ($part === '' || str_contains($part, ':') || (int) $part > 255) { return; }
            $parts[$index] = (int) $part;
        }
        $this->attributes[$parts[0]] = implode($separator, $parts);
    }
}
