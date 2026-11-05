CREATE TABLE `mc_account_social` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `id_account` INT UNSIGNED NOT NULL,
    `provider` VARCHAR(50) NOT NULL, -- Ex: 'google', 'facebook', 'github'
    `provider_uid` VARCHAR(255) NOT NULL, -- L'ID unique fourni par Google/Facebook
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`id_account`) REFERENCES `mc_account`(`id_account`) ON DELETE CASCADE,
    UNIQUE KEY `idx_provider_uid` (`provider`, `provider_uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE mc_magixaccount_config ADD manual_validation TINYINT(1) NOT NULL DEFAULT 0;