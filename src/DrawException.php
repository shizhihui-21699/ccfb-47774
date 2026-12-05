<?php

declare(strict_types=1);

namespace TennisDraw;

/**
 * 抽签服务的业务异常。所有可预期的规则/配置错误都抛本异常（或其子类），
 * HTTP 层据此返回 4xx，而不是 500。
 *
 * 注意：PHP Exception 已有 int 型 $code 属性，这里用 $errorCode 存放字符串错误码。
 */
class DrawException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'DRAW_ERROR', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
