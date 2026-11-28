<?php

declare(strict_types=1);

/**
 * API エラーを表す例外。Response::error は終了せずこれを投げ、
 * エントリポイントの例外ハンドラが JSON 化する。
 * MCP ハンドラはこれをキャッチしてツールエラーに変換する。
 */
final class ApiError extends RuntimeException
{
    public function __construct(
        private string $errorCode,
        string $message,
        private int $status = 400,
        private ?array $fields = null
    ) {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function fields(): ?array
    {
        return $this->fields;
    }
}
