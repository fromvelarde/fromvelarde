<?php
declare(strict_types=1);

/** Conexión PDO a SQLite (crea y migra el esquema la primera vez). */
function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $ruta = env('DB_PATH', RADAR_DATA . '/radar.sqlite');
    $pdo = new PDO('sqlite:' . $ruta, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    @$pdo->exec('PRAGMA journal_mode = WAL');
    migrar($pdo);
    return $pdo;
}

function migrar(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS usuarios (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            usuario TEXT NOT NULL UNIQUE,
            hash TEXT NOT NULL,
            creado TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE TABLE IF NOT EXISTS convocatorias (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            titulo TEXT NOT NULL,
            organizacion TEXT NOT NULL DEFAULT '',
            descripcion TEXT NOT NULL DEFAULT '',
            fecha_limite TEXT,              -- ISO 8601 con zona, p.ej. 2026-12-20T14:00:00+01:00
            zona TEXT NOT NULL DEFAULT 'Europe/Madrid',
            requisitos TEXT NOT NULL DEFAULT '[]',   -- JSON [{\"texto\":..., \"hecho\":bool}]
            documentos TEXT NOT NULL DEFAULT '[]',
            monto TEXT NOT NULL DEFAULT '',
            ambito TEXT NOT NULL DEFAULT '',
            enlace_aplicacion TEXT NOT NULL DEFAULT '',
            url_original TEXT NOT NULL DEFAULT '',
            imagen TEXT NOT NULL DEFAULT '',
            estado TEXT NOT NULL DEFAULT 'por_revisar',
            notas TEXT NOT NULL DEFAULT '',
            aviso_amarillo INTEGER NOT NULL DEFAULT 0,
            aviso_rojo INTEGER NOT NULL DEFAULT 0,
            creado TEXT NOT NULL DEFAULT (datetime('now')),
            actualizado TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE INDEX IF NOT EXISTS idx_conv_fecha ON convocatorias(fecha_limite);
        CREATE TABLE IF NOT EXISTS ajustes (
            clave TEXT PRIMARY KEY,
            valor TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS intentos_login (
            ip TEXT NOT NULL,
            ts INTEGER NOT NULL
        );
    ");
}
