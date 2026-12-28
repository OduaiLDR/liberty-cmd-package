<?php

declare(strict_types=1);

namespace Cmd\Reports\Pmod\Contracts;

/** Forth CRM tasks, for the requests a person has to finish. */
interface PmodTaskGateway
{
    /**
     * @param array<string, mixed> $payload
     * @return string|null the new task's id, or null when it could not be created
     */
    public function createTask(string $tenantId, array $payload): ?string;

    /** @return array<string, mixed>|null null when the task is gone or could not be read */
    public function getTask(string $tenantId, string $taskId): ?array;
}
