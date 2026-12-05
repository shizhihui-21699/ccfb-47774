<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

use TennisDraw\DrawException;

/**
 * 抽签约束无解：用于批次回溯失败与保护深度阶梯重抽。
 * 与配置错误类异常区分——无解是随机约束问题，应触发回溯/放宽而非直接报错给用户。
 */
final class InfeasibleDrawException extends DrawException
{
    public function __construct(string $message, string $errorCode = 'INFEASIBLE', ?\Throwable $previous = null)
    {
        parent::__construct($message, $errorCode, $previous);
    }
}
