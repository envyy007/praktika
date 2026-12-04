<?php
/** Первый запуск: создаём базу и сами импортируем sql/tarelka.sql..install не нужен. */
function tarelka_auto_setup(): bool
{
    $file = dirname(__DIR__) . '/sql/tarelka.sql';
    if (!is_file($file)) return false;
    try {
        // Подключаемся к MySQL без выбора базы — её может ещё не быть
        $srv = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';charset=utf8mb4',
            DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        try { $srv->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '` CHARACTER SET utf8mb4'); } catch (Throwable $e) {}
        $srv->exec('USE `' . DB_NAME . '`');
        if (count($srv->query('SHOW TABLES')->fetchAll()) >= 20) return true; // уже готова
        foreach (sql_statements(file_get_contents($file)) as $stmt) { $srv->exec($stmt); }
        return true;
    } catch (Throwable $e) { return false; }
}
