<?php
declare(strict_types=1);

/**
 * Punto único de acceso a la base de datos.
 *
 * Toda la aplicación pide la conexión con Conexion::obtener(). Así:
 *  - se abre UNA sola conexión por petición (patrón singleton sencillo);
 *  - las opciones de PDO se configuran en un único sitio.
 */
final class Conexion
{
    private static ?PDO $pdo = null;

    public static function obtener(): PDO
    {
        if (self::$pdo === null) {
            $c = require __DIR__ . '/../config.php';

            $dsn = "mysql:host={$c['host']};port={$c['puerto']};dbname={$c['bd']};charset={$c['charset']}";

            self::$pdo = new PDO($dsn, $c['usuario'], $c['clave'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        }
        return self::$pdo;
    }

    /** Solo para la demo de la transacción: fuerza una conexión nueva. */
    public static function cerrar(): void
    {
        self::$pdo = null;
    }
}
