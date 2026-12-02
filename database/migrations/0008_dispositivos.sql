-- =====================================================================
-- Aparelhos para notificação push (Firebase Cloud Messaging).
-- Global (por usuário, não por escola): o mesmo app recebe avisos de
-- todas as escolas da pessoa; a notificação leva o escola_id nos dados.
-- =====================================================================

CREATE TABLE dispositivos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    usuario_id BIGINT UNSIGNED NOT NULL,
    token VARCHAR(512) NOT NULL,
    token_hash CHAR(64) GENERATED ALWAYS AS (SHA2(token, 256)) STORED,
    plataforma ENUM('android','ios','web') NOT NULL,
    descricao VARCHAR(100) NULL,
    ultimo_envio_em DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dispositivos_token (token_hash),
    KEY ix_dispositivos_usuario (usuario_id),
    CONSTRAINT fk_dispositivos_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
