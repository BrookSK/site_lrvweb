<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database;

/**
 * Armazena os envios do formulário de contato do site.
 *
 * Toda mensagem é gravada no banco ANTES da tentativa de envio por e-mail,
 * assim nenhum contato se perde se o SMTP falhar.
 */
class ContactMessageStore
{
    public const CREATE_TABLE_SQL = "
        CREATE TABLE IF NOT EXISTS `contact_messages` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(150) NOT NULL,
            `email` VARCHAR(200) NOT NULL,
            `phone` VARCHAR(30) NULL,
            `subject` VARCHAR(200) NOT NULL,
            `message` TEXT NOT NULL,
            `locale` VARCHAR(5) NULL,
            `ip_address` VARCHAR(45) NULL,
            `user_agent` VARCHAR(255) NULL,
            `email_status` ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
            `email_error` TEXT NULL,
            `is_read` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_contact_messages_created` (`created_at`),
            INDEX `idx_contact_messages_read` (`is_read`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ";

    private static bool $tableChecked = false;

    /**
     * Garante que a tabela existe (caso a migration ainda não tenha sido executada no servidor).
     */
    public static function ensureTable(): void
    {
        if (self::$tableChecked) {
            return;
        }
        Database::getInstance()->getPdo()->exec(self::CREATE_TABLE_SQL);
        self::$tableChecked = true;
    }

    /**
     * Grava um novo envio e retorna o ID.
     */
    public static function create(array $data): int
    {
        self::ensureTable();

        return (int) Database::getInstance()->insert('contact_messages', [
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'subject' => $data['subject'],
            'message' => $data['message'],
            'locale' => $data['locale'] ?? null,
            'ip_address' => $data['ip_address'] ?? null,
            'user_agent' => isset($data['user_agent']) ? mb_substr((string) $data['user_agent'], 0, 255) : null,
            'email_status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Atualiza o status do envio por e-mail.
     */
    public static function setEmailStatus(int $id, string $status, ?string $error = null): void
    {
        Database::getInstance()->update(
            'contact_messages',
            ['email_status' => $status, 'email_error' => $error],
            'id = :id',
            ['id' => $id]
        );
    }

    /**
     * Quantidade de mensagens não lidas (para o badge do menu).
     */
    public static function unreadCount(): int
    {
        try {
            self::ensureTable();
            $row = Database::getInstance()->fetchOne("SELECT COUNT(*) AS total FROM contact_messages WHERE is_read = 0");
            return (int) ($row['total'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }
}
