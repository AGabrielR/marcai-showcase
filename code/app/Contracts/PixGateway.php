<?php

namespace App\Contracts;


interface PixGateway
{
    public function account(array $credentials): string;

    public function create(array $credentials, array $charge): array;

    public function fetch(array $credentials, string $id): array;

    public function cancel(array $credentials, string $id): void;

    public function validNotification(array $credentials, string $id, ?string $signature, ?string $requestId): bool;
}
