-- OceanLab MX · Migración 001 · Esquema inicial (Fase 1)
-- Motor: MySQL 8 / MariaDB 10.6+ (Hostinger usa MariaDB). Todas las fechas en UTC.
-- Se aplica con: node oceanlab/scripts/migrate.mjs
-- Las decisiones de índices están en docs/ARCHITECTURE_DECISIONS.md (ADR-006).

CREATE TABLE IF NOT EXISTS schema_migrations (
  version     VARCHAR(64)  NOT NULL PRIMARY KEY,
  applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS data_sources (
  id                       SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code                     VARCHAR(48)  NOT NULL,
  name                     VARCHAR(160) NOT NULL,
  provider                 VARCHAR(160) NOT NULL,
  base_url                 VARCHAR(255) NOT NULL,
  docs_url                 VARCHAR(255) NULL,
  source_type              ENUM('model','observation','forecast','advisory','satellite') NOT NULL,
  license                  VARCHAR(120) NOT NULL,
  attribution              VARCHAR(255) NOT NULL,
  enabled                  TINYINT(1)   NOT NULL DEFAULT 1,
  update_interval_minutes  SMALLINT UNSIGNED NOT NULL,
  stale_after_minutes      SMALLINT UNSIGNED NOT NULL,
  created_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_data_sources_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stations (
  id             SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code           VARCHAR(48)  NOT NULL,
  external_id    VARCHAR(64)  NULL,
  name           VARCHAR(120) NOT NULL,
  station_type   ENUM('virtual','physical','model_point') NOT NULL,
  latitude       DECIMAL(8,5) NOT NULL,
  longitude      DECIMAL(8,5) NOT NULL,
  region         VARCHAR(80)  NOT NULL,
  ocean_region   VARCHAR(80)  NOT NULL,
  timezone       VARCHAR(64)  NOT NULL,
  description    VARCHAR(500) NULL,
  active         TINYINT(1)   NOT NULL DEFAULT 1,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_stations_code (code),
  CONSTRAINT chk_stations_lat CHECK (latitude BETWEEN -90 AND 90),
  CONSTRAINT chk_stations_lon CHECK (longitude BETWEEN -180 AND 180)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS variables (
  id              SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code            VARCHAR(48)  NOT NULL,
  name_es         VARCHAR(120) NOT NULL,
  name_en         VARCHAR(120) NOT NULL,
  description     VARCHAR(500) NULL,
  canonical_unit  VARCHAR(24)  NOT NULL,
  -- Límites físicos de plausibilidad. NO son umbrales de peligro.
  physical_min    DOUBLE NOT NULL,
  physical_max    DOUBLE NOT NULL,
  UNIQUE KEY uq_variables_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS observations (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  station_id        SMALLINT UNSIGNED NOT NULL,
  source_id         SMALLINT UNSIGNED NOT NULL,
  variable_id       SMALLINT UNSIGNED NOT NULL,
  observed_at       DATETIME NOT NULL,          -- validez del dato (UTC)
  ingested_at       DATETIME NOT NULL,          -- momento de ingestión (UTC)
  value             DOUBLE   NOT NULL,          -- en unidad canónica
  original_value    DOUBLE   NOT NULL,
  original_unit     VARCHAR(24) NOT NULL,
  data_class        ENUM('OBSERVED','MODEL_ANALYSIS','HISTORICAL') NOT NULL,
  quality_flag      ENUM('GOOD','SUSPECT','BAD') NOT NULL,
  transform         VARCHAR(120) NOT NULL,      -- método de transformación aplicado
  source_lat        DECIMAL(8,5) NULL,          -- celda del modelo que respondió
  source_lon        DECIMAL(8,5) NULL,
  source_record_id  VARCHAR(120) NULL,
  model_version     VARCHAR(80)  NULL,
  UNIQUE KEY uq_obs (station_id, source_id, variable_id, observed_at),
  KEY ix_obs_station_time (station_id, observed_at),
  KEY ix_obs_station_var_time (station_id, variable_id, observed_at),
  KEY ix_obs_source_ingested (source_id, ingested_at),
  CONSTRAINT fk_obs_station  FOREIGN KEY (station_id)  REFERENCES stations(id),
  CONSTRAINT fk_obs_source   FOREIGN KEY (source_id)   REFERENCES data_sources(id),
  CONSTRAINT fk_obs_variable FOREIGN KEY (variable_id) REFERENCES variables(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS forecasts (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  station_id     SMALLINT UNSIGNED NOT NULL,
  source_id      SMALLINT UNSIGNED NOT NULL,
  variable_id    SMALLINT UNSIGNED NOT NULL,
  issued_at      DATETIME NOT NULL,   -- ver ADR-008: hora de obtención truncada a la hora
  valid_at       DATETIME NOT NULL,
  horizon_hours  SMALLINT NOT NULL,
  value          DOUBLE   NOT NULL,
  lower_bound    DOUBLE   NULL,
  upper_bound    DOUBLE   NULL,
  forecast_type  ENUM('FORECAST','AI_FORECAST') NOT NULL,
  model_version  VARCHAR(80) NULL,
  ingested_at    DATETIME NOT NULL,
  UNIQUE KEY uq_fc (station_id, source_id, variable_id, issued_at, valid_at),
  KEY ix_fc_station_var_valid (station_id, variable_id, valid_at),
  KEY ix_fc_source_ingested (source_id, ingested_at),
  CONSTRAINT fk_fc_station  FOREIGN KEY (station_id)  REFERENCES stations(id),
  CONSTRAINT fk_fc_source   FOREIGN KEY (source_id)   REFERENCES data_sources(id),
  CONSTRAINT fk_fc_variable FOREIGN KEY (variable_id) REFERENCES variables(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quality_events (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  station_id   SMALLINT UNSIGNED NULL,
  source_id    SMALLINT UNSIGNED NULL,
  variable_id  SMALLINT UNSIGNED NULL,
  event_type   VARCHAR(48)  NOT NULL,
  severity     ENUM('INFO','QUALITY_WARNING','INTEGRATION_ERROR') NOT NULL,
  detected_at  DATETIME     NOT NULL,
  description  VARCHAR(500) NOT NULL,
  dedup_key    VARCHAR(190) NOT NULL,
  resolved_at  DATETIME     NULL,
  KEY ix_qe_open (dedup_key, resolved_at),
  KEY ix_qe_station_time (station_id, detected_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ingestion_runs (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source_id         SMALLINT UNSIGNED NOT NULL,
  job               VARCHAR(32) NOT NULL,
  started_at        DATETIME(3) NOT NULL,
  finished_at       DATETIME(3) NULL,
  status            ENUM('running','ok','partial','failed','skipped') NOT NULL,
  http_status       SMALLINT NULL,
  records_received  INT UNSIGNED NOT NULL DEFAULT 0,
  records_inserted  INT UNSIGNED NOT NULL DEFAULT 0,
  records_rejected  INT UNSIGNED NOT NULL DEFAULT 0,
  error_message     VARCHAR(500) NULL,
  duration_ms       INT UNSIGNED NULL,
  KEY ix_runs_source_started (source_id, started_at),
  CONSTRAINT fk_runs_source FOREIGN KEY (source_id) REFERENCES data_sources(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tablas reservadas para fases posteriores (se crean vacías para fijar el contrato).
CREATE TABLE IF NOT EXISTS daily_summaries (
  station_id   SMALLINT UNSIGNED NOT NULL,
  variable_id  SMALLINT UNSIGNED NOT NULL,
  day          DATE NOT NULL,
  n            INT UNSIGNED NOT NULL,
  min_value    DOUBLE NOT NULL,
  max_value    DOUBLE NOT NULL,
  mean_value   DOUBLE NOT NULL,
  PRIMARY KEY (station_id, variable_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS model_registry (
  id                  SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  model_name          VARCHAR(120) NOT NULL,
  model_version       VARCHAR(40)  NOT NULL,
  framework           VARCHAR(60)  NOT NULL,
  training_dataset    VARCHAR(255) NULL,
  training_date       DATETIME     NULL,
  evaluation_metrics  JSON         NULL,
  artifact_path       VARCHAR(255) NULL,
  status              ENUM('planned','training','evaluated','published','retired') NOT NULL DEFAULT 'planned',
  UNIQUE KEY uq_model (model_name, model_version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS experimental_events (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  station_id   SMALLINT UNSIGNED NOT NULL,
  variable_id  SMALLINT UNSIGNED NOT NULL,
  detected_at  DATETIME NOT NULL,
  method       VARCHAR(80) NOT NULL,
  score        DOUBLE NULL,
  description  VARCHAR(500) NOT NULL,
  KEY ix_exp_station_time (station_id, detected_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS scientific_reports (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  report_date   DATE NOT NULL,
  generated_at  DATETIME NOT NULL,
  format        VARCHAR(16) NOT NULL,
  path          VARCHAR(255) NOT NULL,
  UNIQUE KEY uq_report (report_date, format)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
