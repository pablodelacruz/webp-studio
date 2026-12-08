# 2.2.0: peso de las imágenes e interfaz por tareas

## Problema

- Calidad 100 con ImageMagick produce WebP sin pérdida: una foto JPG de 580 KB acabó en 3,4 MB. El editor de
  WordPress, además, conserva ese modo al crear miniaturas o recodificar, así que también pesan de más.
- Nada limita el tamaño: una imagen de 3000 px se sirve entera en una caja de 470 px.
- La pantalla repite textos, llama "Pendientes" a tres cosas y mezcla borrar con trabajar.
- Escanear habilita el borrado de originales por cron aunque "Conservar originales" esté elegido.

## Decisiones

El usuario delegó las decisiones y revisa al final.

### Conversión
1. **Calidad máxima 95** en todas partes (formulario, CLI, vista previa, codificador). Un 100 ya guardado se trata
   como 95. Así nunca se entra en el modo sin pérdida.
2. **`max_size`** (lado mayor, px; 0 = sin límite; si no, 320–10000). Instalaciones nuevas: 1600. Las existentes se
   quedan en 0 hasta que alguien lo elija: actualizar no debe reducir imágenes en silencio. No amplía nunca.
3. **Si el WebP no pesa menos que el original, no se usa**: se borra el WebP recién creado, el original sigue
   sirviéndose y queda el motivo `webp_larger`. No se aplica a un WebP adoptado.
4. Calidad por defecto de instalaciones nuevas: 88 (medida con fotos reales). Preajustes: 75, 88 y 95.

### Aligerar WebP existentes
5. Candidato: archivo `.webp` de más de 50 KB que sea sin pérdida, o cuyo lado mayor supere `max_size` (esto último
   solo el archivo principal). Nunca los animados ni los que superan `MAX_PIXELS`.
6. Principal y miniaturas se tratan por separado, cada uno a partir de sí mismo: mismos nombres, mismas URLs.
   Las miniaturas conservan sus dimensiones.
7. Se decodifica a un PNG temporal antes de codificar: si se abre el WebP directamente, WordPress conserva el modo
   sin pérdida.
8. Solo se reemplaza si el resultado es válido y pesa al menos un 10 % menos.
9. Antes de reemplazar el **principal** se copia a `uploads/webp-studio-backup/<ruta>` y se verifica el tamaño. Sin
   copia no hay reemplazo. Una copia existente no se sobrescribe. Para ~670 imágenes es el único máster.
10. Reemplazo atómico (temporal en la misma carpeta y `rename`). Después se sincronizan ancho, alto y peso en los
    metadatos, también si otro adjunto que comparte el archivo ya lo había aligerado.
11. Trabajo manual, en segundo plano, del adjunto más nuevo al más antiguo: lo que sale en la portada va primero.
12. Los WebP que suben los editores pasan por lo mismo al subirse, si la conversión automática está activa.
13. Se puede deshacer todo (restaura las copias) y borrar las copias. Desinstalar no borra las copias.

### Borrado
14. El cron solo borra originales si "Eliminar después de convertir" está activo. El botón y el comando manuales
    siguen funcionando siempre, porque son una orden explícita.

### Interfaz
15. Tres pestañas: **Ajustes**, **Biblioteca**, **Actividad**.
16. Biblioteca: un resumen y cuatro pasos numerados: 1 Convertir, 2 Aligerar, 3 Actualizar enlaces, 4 Liberar espacio.
    El cuarto va separado y marcado como irreversible. Opciones avanzadas y detalles, plegados en `<details>`.
17. Cada dato y cada aviso aparece una vez. Ningún contador se llama solo "Pendientes".
18. Actividad: una tarjeta con el registro, su interruptor y los motivos de omisión.

## Fuera de alcance
Cambiar las plantillas de Elementor, AVIF y ejecutar el aligerado en producción (se hace tras la revisión).
