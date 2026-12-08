# WebP Studio

Plugin de WordPress que convierte a WebP las imágenes JPEG, PNG y GIF, tanto las que se suben como las que ya están en la biblioteca. También vuelve a comprimir los WebP que pesan demasiado.

Requiere WordPress 5.0 y PHP 7.0 o superior. No usa Composer ni servicios externos.

[Descargar la última versión](https://github.com/pablodelacruz/webp-studio/releases/latest) · [Historial de cambios](CHANGELOG.md) · [Guía de desarrollo](DEVELOPMENT.md)

## Instalación

1. Descarga `webp-studio.zip` de la [última versión](https://github.com/pablodelacruz/webp-studio/releases/latest).
2. En WordPress, ve a **Plugins > Añadir plugin > Subir plugin**, elige el zip y actívalo.
3. Revisa la configuración en **Ajustes > WebP Studio**.

> [!IMPORTANT]
> En una instalación nueva, "Eliminar después de convertir" viene activado. Si quieres quedarte con los JPG y PNG, elige "Conservar originales" antes de subir o convertir imágenes.

## Cómo se usa

Las imágenes nuevas se convierten al subirlas. Para las que ya existen, la pestaña **Biblioteca** tiene cuatro pasos:

| Paso | Qué hace | ¿Se puede deshacer? |
|---|---|---|
| 1. Convertir a WebP | Crea el WebP y sus miniaturas en segundo plano. El original sigue en el disco. | No hay botón para deshacerlo |
| 2. Aligerar WebP pesados | Comprime otra vez los WebP que pesan de más, sin cambiar su URL. | Sí, la imagen principal, mientras conserves las copias |
| 3. Actualizar enlaces | Cambia en el contenido las direcciones `.jpg` y `.png` por su `.webp`. | Sí, mientras conserves el historial |
| 4. Liberar espacio | Borra los originales que nada usa y, si quieres, las copias y el historial. | No |

Antes del paso 4, haz una copia de seguridad del sitio y usa "Simular" para ver qué se borraría.

### Ajustes

| Ajuste | Valor inicial | Notas |
|---|---|---|
| Calidad | 88 | Máximo 95. Con ImageMagick, 100 genera archivos sin pérdida que suelen pesar más que el JPG. |
| Tamaño máximo | 1600 px | Limita el lado mayor de la imagen principal. `0` es sin límite. Si actualizas desde una versión anterior a la 2.2.0, empieza en `0`. |
| Originales | Eliminar después de convertir | El borrado espera a comprobar que ningún contenido usa el archivo. |

## Cuándo se borra un original

WordPress guarda las direcciones de las imágenes como texto dentro de las entradas, así que borrar un `.jpg` recién convertido puede dejar una imagen rota. Por eso el plugin revisa primero el contenido y conserva el original si algo todavía lo usa o si otra imagen comparte su nombre.

El [readme del plugin](webp-studio/readme.txt) explica el proceso completo y responde las preguntas frecuentes.

## WP-CLI

```bash
wp webp-studio status                            # estado general
wp webp-studio config set max_size 1600          # cambiar un ajuste
wp webp-studio run start                         # convertir la biblioteca
wp webp-studio lighten start                     # aligerar los WebP pesados
wp webp-studio queue scan --dry-run              # contar enlaces antiguos sin cambiar nada
wp webp-studio queue purge-originals --dry-run   # ver qué originales se borrarían
```

`wp help webp-studio` muestra todos los comandos.

## Desarrollo

Con Docker y Docker Compose:

```bash
./reset-rebuild.sh
```

Este comando borra los volúmenes de Docker del proyecto y monta un WordPress limpio con el plugin activo. [DEVELOPMENT.md](DEVELOPMENT.md) explica las pruebas, el empaquetado y cómo publicar una versión. El vocabulario del proyecto está en [GLOSSARY.md](GLOSSARY.md).

## Seguridad

Informa de las vulnerabilidades [en privado](https://github.com/pablodelacruz/webp-studio/security/advisories/new), sin abrir un issue público.

## Licencia

[GPLv2 o posterior](https://www.gnu.org/licenses/gpl-2.0.html).
