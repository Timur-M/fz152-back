<?php

namespace App\Models\SiteCheck;

/**
 * Когда скрипт загружает счётчик: сразу при открытии страницы или только после согласия на cookie.
 * Скрипты не выполняются: код разбирается, находится функция, которая подключает счётчик,
 * и по цепочке вызовов проверяется, вызывается ли она без условия о согласии.
 * Если понять нельзя — ответ unknown («проверьте вручную»).
 */
class SiteCheckScript
{
    /** Признак проверки согласия в условии или обработчике. */
    private const CONSENT_PATTERN = '/consent|cookie|accept|agree|gdpr|соглас|===?\s*["\']all["\']|allow(ed)?_?(all|analytics|stat)/i';

    /** Разбираемый скрипт. */
    private static string $source = '';

    /** Тот же скрипт, где строки, комментарии и регулярные выражения заменены пробелами. */
    private static string $masked = '';

    /** Блоки { … }: [позиция «{», позиция «}»], самые внутренние — первыми. */
    private static array $blocks = [];

    /** Уже найденные состояния функций: имя => состояние. */
    private static array $functionStates = [];

    /**
     * Состояние места, где в скрипте встречается строка.
     *
     * @return string|null immediate — выполняется сразу, gated — после согласия или действия, unknown — не понять;
     *                     null — строки в скрипте нет.
     */
    public static function needleState(string $source, string $needle): ?string
    {
        if ($source !== self::$source || '' === self::$masked) {
            self::$source = $source;
            self::$masked = self::mask($source);
            self::$blocks = [];
            $stack = [];
            $length = strlen(self::$masked);
            for ($i = 0; $i < $length; $i++) {
                if ('{' === self::$masked[$i]) {
                    $stack[] = $i;
                } elseif ('}' === self::$masked[$i] && $stack) {
                    self::$blocks[] = [array_pop($stack), $i];
                }
            }
            usort(self::$blocks, function ($first, $second) {
                return $second[0] - $first[0];
            });
        }
        self::$functionStates = [];
        $position = stripos(self::$source, $needle);
        if (false === $position) {
            return null;
        }
        return self::stateAt($position, 0);
    }

    /** Заменяет строки, комментарии и регулярные выражения пробелами той же длины — чтобы скобки внутри них не мешали разбору. */
    private static function mask(string $source): string
    {
        $out = $source;
        $length = strlen($source);
        $i = 0;
        while ($i < $length) {
            $char = $source[$i];
            $next = '';
            if ($i + 1 < $length) {
                $next = $source[$i + 1];
            }
            if ('/' === $char && '/' === $next) {
                $end = strpos($source, "\n", $i);
                if (false === $end) {
                    $end = $length;
                }
            } elseif ('/' === $char && '*' === $next) {
                $end = strpos($source, '*/', $i + 2);
                if (false === $end) {
                    $end = $length;
                } else {
                    $end = $end + 2;
                }
            } elseif ('/' === $char && self::regexAllowed($source, $i)) {
                // Регулярное выражение /…/flags: внутри могут быть кавычки и скобки
                $end = $i + 1;
                $inClass = false;
                while ($end < $length && "\n" !== $source[$end]) {
                    $current = $source[$end];
                    if ('\\' === $current) {
                        $end += 2;
                        continue;
                    }
                    if ('[' === $current) {
                        $inClass = true;
                    } elseif (']' === $current) {
                        $inClass = false;
                    } elseif ('/' === $current && !$inClass) {
                        break;
                    }
                    $end++;
                }
                $end++;
                while ($end < $length && ctype_alpha($source[$end])) {
                    $end++;
                }
                $end = min($length, $end);
            } elseif ('"' === $char || "'" === $char || '`' === $char) {
                $end = $i + 1;
                while ($end < $length && $source[$end] !== $char) {
                    if ('\\' === $source[$end]) {
                        $end += 2;
                    } else {
                        $end += 1;
                    }
                }
                $end = min($length, $end + 1);
            } else {
                $i++;
                continue;
            }
            for ($k = $i; $k < $end; $k++) {
                if ("\n" !== $out[$k]) {
                    $out[$k] = ' ';
                }
            }
            $i = $end;
        }
        return $out;
    }

    /** Может ли «/» в этой позиции начинать регулярное выражение (а не деление). */
    private static function regexAllowed(string $source, int $position): bool
    {
        $j = $position - 1;
        while ($j >= 0 && ctype_space($source[$j])) {
            $j--;
        }
        if ($j < 0) {
            return true;
        }
        if (false !== strpos('(,=:[!&|?{};+-*%<>~^', $source[$j])) {
            return true;
        }
        $from = max(0, $j - 10);
        return (bool) preg_match('/(?:^|[^\w$])(return|typeof|case|in|of|void|delete)$/', substr($source, $from, $j - $from + 1));
    }

    /** Текст перед «{» до предыдущего ; { } — «function name()», «if (…)», «addEventListener('click', function ()». */
    private static function head(int $open): string
    {
        $i = $open - 1;
        $depth = 0;
        while ($i >= 0) {
            $char = self::$masked[$i];
            if (')' === $char) {
                $depth++;
            } elseif ('(' === $char) {
                $depth--;
            } elseif ($depth <= 0 && (';' === $char || '{' === $char || '}' === $char)) {
                break;
            }
            $i--;
        }
        return substr(self::$source, $i + 1, $open - $i - 1);
    }

    /** Начало оператора, в котором стоит позиция (для однострочных if и &&). */
    private static function statementPrefix(int $position): string
    {
        $i = $position - 1;
        while ($i >= 0 && !in_array(self::$masked[$i], [';', '{', '}'], true)) {
            $i--;
        }
        return substr(self::$source, $i + 1, $position - $i - 1);
    }

    /** Текст между позициями без вложенных блоков { … } — только операторы этого уровня. */
    private static function topLevel(int $from, int $to): string
    {
        $out = '';
        $depth = 0;
        $start = 0;
        for ($i = $from; $i < $to; $i++) {
            $char = self::$masked[$i];
            if ('{' === $char) {
                if (0 === $depth) {
                    $start = $i + 1;
                }
                $depth++;
                continue;
            }
            if ('}' === $char) {
                $depth = max(0, $depth - 1);
                // «if (…) { return; }» — сохраняем return, остальное содержимое блока отбрасываем
                $blockText = substr(self::$source, $start, $i - $start);
                if (0 === $depth && preg_match('/^\s*return\b[^;]*;?\s*$/', $blockText)) {
                    $out .= ' return;';
                } else {
                    $out .= ';';
                }
                continue;
            }
            if (0 === $depth) {
                $out .= self::$source[$i];
            }
        }
        return $out;
    }

    /** immediate | gated | unknown для позиции в коде. */
    private static function stateAt(int $position, int $depth): string
    {
        if ($depth > 6) {
            return 'unknown';
        }
        $prefix = self::statementPrefix($position);
        if (preg_match('/\bif\s*\((.*)\)/s', $prefix, $condition) && preg_match(self::CONSENT_PATTERN, $condition[1])) {
            return 'gated';
        }
        if (preg_match('/&&\s*$/', $prefix) && preg_match(self::CONSENT_PATTERN, $prefix)) {
            return 'gated';
        }
        foreach (self::$blocks as $block) {
            if ($block[0] >= $position || $block[1] <= $position) {
                continue;
            }
            $head = self::head($block[0]);

            // Ранний выход из функции без согласия: if (!consent) return; — только на верхнем уровне этого блока
            $body = self::topLevel($block[0] + 1, $position);
            if (preg_match('/if\s*\(([^;]*?)\)\s*return\b/s', $body, $returnCondition) && preg_match(self::CONSENT_PATTERN, $returnCondition[1])) {
                return 'gated';
            }

            if (preg_match('/\bif\s*\((.*)\)\s*$/s', $head, $condition)) {
                if (preg_match(self::CONSENT_PATTERN, $condition[1])) {
                    return 'gated';
                }
                continue;
            }

            $isListener = preg_match('/addEventListener\s*\(\s*["\']([\w:.-]+)["\']/', $head, $event);
            if (!$isListener) {
                $isListener = preg_match('/\.on(click|submit|change)\s*=/', $head, $event);
            }
            if ($isListener) {
                $pageEvents = ['domcontentloaded', 'load', 'readystatechange', 'pageshow'];
                if (!in_array(strtolower($event[1]), $pageEvents, true)) {
                    return 'gated'; // клик по кнопке, отправка формы, событие согласия
                }
                continue;
            }

            $isFunction = preg_match('/function\s+([\w$]+)\s*\([^)]*\)\s*$/', $head, $function);
            if (!$isFunction) {
                $isFunction = preg_match('/([\w$]+)\s*[:=]\s*(?:async\s+)?function\s*[\w$]*\s*\([^)]*\)\s*$/', $head, $function);
            }
            if (!$isFunction) {
                $isFunction = preg_match('/([\w$]+)\s*[:=]\s*(?:async\s*)?\(?[\w$,\s]*\)?\s*=>\s*$/', $head, $function);
            }
            if ($isFunction) {
                return self::callsState($function[1], $block[0], $depth + 1);
            }
            // Анонимная функция-обёртка, объект, try, цикл — смотрим выше
        }
        return 'immediate';
    }

    /** Как вызывается функция с этим именем: если хоть один вызов без согласия — immediate. */
    private static function callsState(string $name, int $definitionPosition, int $depth): string
    {
        if (isset(self::$functionStates[$name])) {
            return self::$functionStates[$name];
        }
        self::$functionStates[$name] = 'gated'; // защита от рекурсии

        $results = [];
        $references = 0;
        $pattern = '/(?<![\w$])' . preg_quote($name, '/') . '(?![\w$])/';
        if (preg_match_all($pattern, self::$masked, $hits, PREG_OFFSET_CAPTURE)) {
            foreach ($hits[0] as $hit) {
                $position = $hit[1];
                $after = substr(self::$masked, $position + strlen($name), 40);
                $before = substr(self::$masked, max(0, $position - 12), min(12, $position));
                $isDefinition = preg_match('/function\s*$/', $before)
                    || (abs($position - $definitionPosition) < 200 && preg_match('/^\s*[:=]\s*(async\s+)?(function|\()/', $after));
                if ($isDefinition) {
                    continue;
                }
                if (preg_match('/^\s*\(/', $after)) {
                    $results[] = self::stateAt($position, $depth);
                } else {
                    $references++; // функцию передали как обработчик или сохранили — вызовут по событию
                }
            }
        }

        if (in_array('immediate', $results, true)) {
            $state = 'immediate';
        } elseif (in_array('gated', $results, true) || $references > 0) {
            $state = 'gated';
        } else {
            $state = 'unknown'; // вызовы только непонятные или, видимо, в другом файле
        }
        self::$functionStates[$name] = $state;
        return $state;
    }
}
