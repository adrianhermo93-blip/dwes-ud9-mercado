# UD9 · Mercado del Gremio · Respuestas

**Alumno:** Adrián Hermida Moreno

## Paso 1 · Conexión con PDO

![Paso 1](capturas/paso1.png)

Al cambiar el nombre de la base de datos en ***config.php*** por ***mercado*** sale el error ***SQLSTATE[HY000] [1044] Access denied for user 'daw_user'@'%' to database 'mercado'***. Mi usuario solo tiene permisos sobre mercado_gremio, por eso MySQL dice que no tiene acceso en vez de decir que la base de datos no existe. Como la conexión tiene ***PDO::ERRMODE_EXCEPTION***, el fallo se lanza como excepción y se ve en pantalla en vez de fallar en silencio.

## Paso 2 · Catálogo con filtros

![Paso 2](capturas/paso2.png)

Con la URL ***?orden=nombre;DROP TABLE objetos*** no pasa nada porque el ORDER BY no usa lo que escribe el usuario. El valor se busca en la lista blanca ***self::ORDENES*** y, como no está, se usa ***nombre ASC***. Los nombres de columna no se pueden pasar como parámetro (***:orden***) porque los marcadores solo sirven para valores, por eso se hace con la lista cerrada.

## Paso 3 · Modos de fetch

**1. Con FETCH_NUM, ¿qué índice tiene la primera columna? ¿Es correcto $row[1]?**

La primera columna tiene el índice 0, porque es un array normal de PHP y los índices empiezan en 0. Lo del temario no es correcto: con ***$row[1]*** se coge la segunda columna, no la primera. La primera es ***$row[0]***.

**2. ¿Qué modo usarías para rellenar un select con id y nombre?**

***fetchAll(PDO::FETCH_KEY_PAIR)*** con una consulta de dos columnas (***SELECT id, nombre***). Devuelve un array donde la clave es el id y el valor es el nombre, así que en el foreach se pone la clave en el ***value*** del option y el valor como texto.

## Paso 4 · Alta, modificación y baja

![Paso 4](capturas/paso4.png)

- El objeto ***Martillo &lt;b&gt;de&lt;/b&gt; Thor*** se ve con las etiquetas como texto porque al pintarlo se usa ***e()***, que llama a ***htmlspecialchars()*** y convierte ***<*** y ***>*** en entidades.
- Al crear otro con el mismo nombre, MySQL da el error 1062 (clave UNIQUE duplicada) y sale "Ya existe un objeto con ese nombre".
- Al editar sin cambiar nada sale "No había nada que cambiar" porque ***rowCount()*** devuelve 0: MySQL solo cuenta las filas que de verdad han cambiado.
- La Espada corta de acero no se puede borrar porque está en compras y en zurrones (clave ajena con ON DELETE RESTRICT, error 1451). El martillo sí se borra porque no está en ninguna otra tabla.

## Paso 5 · Inyección SQL y login seguro

![Paso 5](capturas/paso5.png)

**¿Por qué entran los ataques en el login inseguro?**

El login inseguro mete lo que escribe el usuario directamente en el texto del SQL, así que el usuario puede cambiar la consulta.

- Con el usuario ***admin' -- *** la consulta queda ***WHERE usuario = 'admin' -- ' AND password = '...'***. La comilla cierra el texto, y ***--*** con el espacio convierte en comentario todo lo que va detrás, así que la comprobación de la contraseña desaparece y entra como admin.
- Con la contraseña ***' OR '1'='1*** la condición queda ***... AND password = '' OR '1'='1'***. Como el AND va antes que el OR, la condición entera es verdadera para todas las filas y devuelve el primer usuario de la tabla.

En el login seguro no entran porque el usuario va en una sentencia preparada: el texto viaja aparte como un dato y MySQL lo busca tal cual (no existe ningún usuario llamado ***admin' -- ***). Además la contraseña no se compara en el SQL, se comprueba en PHP con ***password_verify()*** contra el hash guardado con ***password_hash()***.

## Paso 6 · La compra como transacción

![Paso 6](capturas/paso6.png)

**¿Qué ha pasado al simular el fallo sin transacción?**

Sin transacción cada consulta se guarda en el momento (autocommit). El UPDATE que resta el oro a Lío se ejecutó y se guardó, y justo después saltó el fallo simulado, así que no llegaron a ejecutarse la bajada de stock, el INSERT en el zurrón ni el registro de la compra. Lío pierde 10 de oro y no recibe nada, y los datos quedan incoherentes.

Con transacción pasa lo mismo hasta el fallo, pero en el catch se hace ***rollBack()*** y se deshace también el UPDATE del oro, así que el oro no cambia. Las cuatro escrituras se hacen todas o ninguna. El ***throw $ex*** después del rollBack es necesario para que la página sepa que la compra ha fallado.

## Paso 7 · Importar un catálogo desde CSV

![Paso 7](capturas/paso7.png)

- Catálogo con errores: "No se ha importado nada (ROLLBACK). Línea 3: Tipo no válido. Línea 4: El precio debe ser un entero mayor que 0." La línea 2 era correcta pero tampoco se guarda, porque todo el fichero va en una sola transacción.
- Catálogo nuevo: 3 nuevos y 2 actualizados. Con ***INSERT ... ON DUPLICATE KEY UPDATE***, ***rowCount()*** devuelve 1 si inserta y 2 si actualiza. La Poción de curación pasa a costar 22.

## Qué me ha costado más

Lo que más me ha costado no ha sido el código sino el entorno. Mi Docker no venía preparado para esta unidad: el usuario de MySQL no tenía permisos sobre la base de datos mercado_gremio y la imagen de PHP no tenía la extensión mysqli, así que el paso 9 no funcionaba. Lo solucioné dando permisos con un GRANT desde root y añadiendo mysqli al Dockerfile.

También me pasó que en el paso 4 la página seguía diciendo "Falta por programar" aunque el código ya estaba bien. Era la caché de PHP (OPcache), que seguía usando la versión anterior del archivo porque la fecha de modificación no había cambiado. Se arregla recargando PHP-FPM.

Del código, lo que más me costó entender fue la compra del paso 6: por qué hay que volver a lanzar la excepción después del rollBack(). Hasta que no probé la opción sin transacción y vi que Lío perdía el oro sin recibir nada, no vi claro para qué sirve la transacción.
