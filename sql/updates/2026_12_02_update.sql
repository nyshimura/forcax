-- Migration: 2026_12_02_update.sql
-- Cria tabela de histórico multiplayer, setting do GA4 e limpa palavras arcaicas/PT-PT

CREATE TABLE IF NOT EXISTS `multiplayer_games` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `match_id` varchar(64) NOT NULL,
  `room_code` varchar(10) NOT NULL,
  `player_uuid` varchar(64) NOT NULL,
  `player_name` varchar(50) NOT NULL,
  `is_win` tinyint(1) NOT NULL DEFAULT 0,
  `is_draw` tinyint(1) NOT NULL DEFAULT 0,
  `score` int(11) NOT NULL DEFAULT 0,
  `mistakes` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_match_player` (`match_id`, `player_uuid`),
  KEY `idx_player_uuid` (`player_uuid`),
  KEY `idx_score` (`score`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('google_analytics_id', '');

DELETE FROM `dictionary`
WHERE `language` = 'pt'
  AND `word` IN (
    'MARTHA','DAPHNE','ELLA','BELLA','ALPHA','THERESA','VILLA','GEMMA','DELLA',
    'THESE','GALLO','GAMMA','MATHIAS','RALLO','BELLO','NANNA','NELLE','CALLISTO',
    'MARCELLA','CAMILLO','VALLE','PHLOX','ALLI','CAPELLA','NELLA','COROLLA',
    'UMBRELLA','PELLE','ÓPTIMO','FACTO','ACÇÃO','CONCELHO','MANCHESTER'
  );

UPDATE `dictionary` SET `hint` = 'Terreno baixo e alagadiço coberto de água estagnada e vegetação.' WHERE `language` = 'pt' AND `word` = 'PÂNTANO';
UPDATE `dictionary` SET `hint` = 'Título dado a antigos príncipes e governantes na Índia.' WHERE `language` = 'pt' AND `word` = 'RAJA';
UPDATE `dictionary` SET `hint` = 'Aquilo que envolve, cobre ou reveste; embrulho.' WHERE `language` = 'pt' AND `word` = 'INVÓLUCRO';
UPDATE `dictionary` SET `hint` = 'Última rainha ativa do Egito Antigo, no século I a.C.' WHERE `language` = 'pt' AND `word` = 'CLEOPATRA';
UPDATE `dictionary` SET `hint` = 'Personagem feminina principal da tragédia Otelo, de Shakespeare.' WHERE `language` = 'pt' AND `word` = 'DESDÊMONA';
