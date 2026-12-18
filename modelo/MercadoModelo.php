<?php
declare(strict_types=1);

/**
 * Operaciones del mercado que tocan varias tablas a la vez:
 * compras (transacción), estadísticas e importación/exportación CSV.
 */
final class MercadoModelo
{
    /** Pasos ejecutados en la última compra, para enseñarlos en pantalla. */
    public array $traza = [];

    public function __construct(private PDO $pdo) {}

    /**
     * Un aventurero compra $cantidad unidades de un objeto.
     *
     * Son CUATRO escrituras que tienen que ocurrir todas o ninguna:
     *   1. restar el oro al aventurero
     *   2. restar el stock al objeto
     *   3. meter el objeto en su zurrón
     *   4. registrar la compra
     *
     * @param bool $conTransaccion false = versión SIN transacción (para ver el problema)
     * @param bool $forzarFallo    true  = simula un fallo justo después de cobrar el oro
     * @throws DomainException si no hay oro o stock suficiente
     * @throws PDOException     si falla la base de datos
     */
    public function comprar(int $aventureroId, int $objetoId, int $cantidad, bool $conTransaccion = true, bool $forzarFallo = false): void
    {
        $this->traza = [];
        if ($cantidad < 1) {
            throw new DomainException('La cantidad debe ser al menos 1.');
        }

        try {
            if ($conTransaccion) {
                $this->pdo->beginTransaction();
                $this->traza[] = 'BEGIN: empieza la transacción.';
            } else {
                $this->traza[] = 'Sin transacción: cada consulta se guarda en cuanto se ejecuta (autocommit).';
            }

            $bloqueo = $conTransaccion ? ' FOR UPDATE' : '';

            $stmt = $this->pdo->prepare('SELECT nombre, oro FROM aventureros WHERE id = ?' . $bloqueo);
            $stmt->execute([$aventureroId]);
            $aventurero = $stmt->fetch();

            $stmt = $this->pdo->prepare('SELECT nombre, precio, stock FROM objetos WHERE id = ?' . $bloqueo);
            $stmt->execute([$objetoId]);
            $objeto = $stmt->fetch();

            if ($aventurero === false || $objeto === false) {
                throw new DomainException('El aventurero o el objeto no existe.');
            }

            $total = $objeto['precio'] * $cantidad;
            $this->traza[] = "SELECT{$bloqueo}: {$aventurero['nombre']} tiene {$aventurero['oro']} de oro; "
                . "{$objeto['nombre']} cuesta {$objeto['precio']} y quedan {$objeto['stock']}.";

            if ($objeto['stock'] < $cantidad) {
                throw new DomainException("No hay stock suficiente de {$objeto['nombre']}: quedan {$objeto['stock']}.");
            }
            if ($aventurero['oro'] < $total) {
                throw new DomainException("{$aventurero['nombre']} no tiene oro suficiente: necesita {$total} y tiene {$aventurero['oro']}.");
            }

            $stmt = $this->pdo->prepare('UPDATE aventureros SET oro = oro - :total WHERE id = :id');
            $stmt->execute([':total' => $total, ':id' => $aventureroId]);
            $this->traza[] = "UPDATE aventureros: se restan {$total} de oro.";

            if ($forzarFallo) {
                throw new RuntimeException('Fallo simulado tras cobrar');
            }

            $stmt = $this->pdo->prepare('UPDATE objetos SET stock = stock - :cantidad WHERE id = :id');
            $stmt->execute([':cantidad' => $cantidad, ':id' => $objetoId]);
            $this->traza[] = "UPDATE objetos: el stock baja en {$cantidad}.";

            $stmt = $this->pdo->prepare(
                'INSERT INTO zurron (aventurero_id, objeto_id, cantidad) VALUES (:a, :o, :c) AS nuevo
                 ON DUPLICATE KEY UPDATE cantidad = zurron.cantidad + nuevo.cantidad'
            );
            $stmt->execute([':a' => $aventureroId, ':o' => $objetoId, ':c' => $cantidad]);
            $this->traza[] = 'INSERT zurron: el objeto entra en el zurrón.';

            $stmt = $this->pdo->prepare(
                'INSERT INTO compras (aventurero_id, objeto_id, cantidad, precio_unitario)
                 VALUES (:a, :o, :c, :p)'
            );
            $stmt->execute([':a' => $aventureroId, ':o' => $objetoId, ':c' => $cantidad, ':p' => $objeto['precio']]);
            $this->traza[] = 'INSERT compras: queda registrada la compra.';

            if ($conTransaccion) {
                $this->pdo->commit();
                $this->traza[] = 'COMMIT: se guardan los cambios.';
            }
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
                $this->traza[] = 'ROLLBACK: se deshace todo lo hecho desde el BEGIN.';
            } else {
                $this->traza[] = 'Error sin transacción: lo que ya se había ejecutado se queda guardado.';
            }
            throw $ex;
        }
    }

    /** Oro gastado por cada aventurero (LEFT JOIN para incluir a quien no ha comprado). */
    public function oroGastadoPorAventurero(): array
    {
        return $this->pdo->query(
            'SELECT a.nombre, COALESCE(SUM(c.cantidad * c.precio_unitario), 0) AS gastado
               FROM aventureros a
          LEFT JOIN compras c ON c.aventurero_id = a.id
              WHERE a.usuario <> \'admin\'
           GROUP BY a.id, a.nombre
           ORDER BY gastado DESC'
        )->fetchAll();
    }

    public function ultimasCompras(int $limite = 10): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.fecha, a.nombre AS aventurero, o.nombre AS objeto,
                    c.cantidad, c.precio_unitario, c.cantidad * c.precio_unitario AS total
               FROM compras c
               JOIN aventureros a ON a.id = c.aventurero_id
               JOIN objetos o     ON o.id = c.objeto_id
           ORDER BY c.fecha DESC, c.id DESC
              LIMIT :limite'
        );
        // LIMIT necesita un entero: con bindValue + PARAM_INT funciona tenga o no
        // activada la emulación de sentencias preparadas
        $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Importa (o actualiza) objetos desde un CSV separado por ';'
     * Cabecera esperada: nombre;tipo;rareza;precio;stock;descripcion
     *
     * Todo el fichero va en UNA transacción: si una línea es incorrecta,
     * no se importa ninguna.
     *
     * @return array{insertados:int, actualizados:int, errores:list<string>}
     */
    public function importarCsv(string $ruta): array
    {
        $resultado = ['insertados' => 0, 'actualizados' => 0, 'errores' => []];
        $esperada  = ['nombre', 'tipo', 'rareza', 'precio', 'stock', 'descripcion'];

        $f = fopen($ruta, 'r');
        if ($f === false) {
            throw new RuntimeException('No se ha podido abrir el fichero.');
        }

        $cabecera = fgetcsv($f, null, ';', '"', '');
        if (is_array($cabecera) && isset($cabecera[0])) {
            $cabecera[0] = preg_replace('/^\xEF\xBB\xBF/', '', $cabecera[0]);
        }
        if ($cabecera !== $esperada) {
            fclose($f);
            throw new DomainException('La cabecera del CSV no es correcta. Tiene que ser: ' . implode(';', $esperada));
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO objetos (nombre, tipo, rareza, precio, stock, descripcion)
             VALUES (:nombre, :tipo, :rareza, :precio, :stock, :descripcion) AS n
             ON DUPLICATE KEY UPDATE tipo = n.tipo, rareza = n.rareza, precio = n.precio,
                                     stock = n.stock, descripcion = n.descripcion'
        );

        try {
            $this->pdo->beginTransaction();
            $linea = 1;

            while (($campos = fgetcsv($f, null, ';', '"', '')) !== false) {
                $linea++;

                if ($campos === [null]) {
                    continue;
                }
                if (count($campos) !== count($esperada)) {
                    $resultado['errores'][] = "Línea $linea: el número de columnas no es correcto.";
                    continue;
                }

                [$d, $errores] = ObjetoModelo::validar(array_combine($esperada, $campos));
                if ($errores) {
                    $resultado['errores'][] = "Línea $linea: " . implode(' ', $errores);
                    continue;
                }

                $stmt->execute([
                    ':nombre'      => $d['nombre'],
                    ':tipo'        => $d['tipo'],
                    ':rareza'      => $d['rareza'],
                    ':precio'      => $d['precio'],
                    ':stock'       => $d['stock'],
                    ':descripcion' => $d['descripcion'] === '' ? null : $d['descripcion'],
                ]);

                if ($stmt->rowCount() === 1) {
                    $resultado['insertados']++;
                } elseif ($stmt->rowCount() === 2) {
                    $resultado['actualizados']++;
                }
            }

            if ($resultado['errores']) {
                $this->pdo->rollBack();
                $resultado['insertados']   = 0;
                $resultado['actualizados'] = 0;
            } else {
                $this->pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        } finally {
            fclose($f);
        }

        return $resultado;
    }
}
