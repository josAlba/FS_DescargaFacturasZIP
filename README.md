# DescargaFacturasZIP

[![Última versión](https://img.shields.io/github/v/release/josAlba/FS_DescargaFacturasZIP?label=versi%C3%B3n)](https://github.com/josAlba/FS_DescargaFacturasZIP/releases/latest)
[![FacturaScripts](https://img.shields.io/badge/FacturaScripts-2025-blue)](https://facturascripts.com)
[![PHP](https://img.shields.io/badge/PHP-%E2%89%A5%208.0-777bb4)](https://www.php.net)
[![Licencia: GPL v3](https://img.shields.io/badge/licencia-GPL%20v3-green)](LICENSE)

Plugin para [FacturaScripts](https://facturascripts.com) que exporta de una sola vez un rango de
facturas de cliente: genera un PDF por factura y los reúne en un único archivo ZIP.

## Características

- **Exportación masiva** por rango de ID interno, con límite superior opcional.
- **Pantallas independientes** para facturas normales y rectificativas.
- **Los mismos PDF que el botón de imprimir**: respeta el formato de impresión automático y el
  idioma de cada cliente.
- **Historial de archivos** para descargar o eliminar los ZIP generados, con purga automática a
  los 30 días.
- **Respeta los permisos de FacturaScripts**: exportar, eliminar y ver solo los datos propios.
- **Preparado para rangos grandes**: procesa las facturas en bloques para contener el uso de memoria.

## Requisitos

| Componente     | Versión                                 |
|----------------|-----------------------------------------|
| FacturaScripts | 2025 o superior (probado en 2025.81)    |
| PHP            | 8.0 o superior (probado en 8.3)         |
| Extensión PHP  | `zip`                                   |

## Instalación

1. Descarga `DescargaFacturasZIP.zip` desde la
   [última versión publicada](https://github.com/josAlba/FS_DescargaFacturasZIP/releases/latest).
2. En FacturaScripts, abre **Administrador → Plugins** y sube el archivo, sin descomprimirlo.
3. Activa **DescargaFacturasZIP**.

Para actualizar, sube el nuevo ZIP del mismo modo. Los archivos ya generados se conservan.

> Usa el archivo `DescargaFacturasZIP.zip` de la versión publicada, no el «Source code» que GitHub
> añade automáticamente.

## Uso

El plugin añade dos opciones al menú **exportar**:

| Pantalla                         | Facturas que incluye                          |
|----------------------------------|-----------------------------------------------|
| **Descargar facturas ZIP**       | Las que no rectifican a otra factura          |
| **Descargar rectificativas ZIP** | Solo las que rectifican a otra factura        |

1. Indica el ID inicial en **Desde ID**.
2. Indica el ID final en **Hasta ID**, o déjalo vacío para llegar hasta la última factura.
3. Pulsa **Generar ZIP**. El archivo aparece en la tabla inferior, listo para descargar.

El rango usa el **ID interno** de la factura (`idfactura`), no su código visible. Lo encontrarás en
la dirección de la página al abrir una factura: `EditFacturaCliente?code=123`.

### Nombres de archivo

Cada PDF se nombra `Factura_<ejercicio>_<serie>_<número>.pdf`; por ejemplo, `Factura_2026_A_15.pdf`.

## Permisos

Se configuran por rol, en cada una de las dos pantallas:

| Permiso                 | Efecto                                                                         |
|-------------------------|--------------------------------------------------------------------------------|
| Permitir exportar       | Necesario para generar y descargar archivos                                    |
| Permitir eliminar       | Necesario para eliminar archivos                                               |
| Mostrar solamente registros del usuario | Limita las facturas a las del usuario, las de su agente y las que no tienen usuario asignado. Sus ZIP se guardan en una carpeta privada |

## Almacenamiento

| Contenido                                  | Carpeta                                  |
|--------------------------------------------|------------------------------------------|
| ZIP de facturas                            | `MyFiles/DescargaFacturasZIP/`           |
| ZIP de rectificativas                      | `MyFiles/DescargaRectificativasZIP/`     |
| ZIP de usuarios limitados a datos propios  | Subcarpeta `usuario_<nick>/` de la anterior |

La purga de archivos con más de 30 días se ejecuta al abrir cada pantalla. El plazo se define en la
constante `DIAS_RETENCION` del controlador. Desinstalar el plugin no elimina estos archivos.

## Resolución de problemas

- **La página agota el tiempo de espera.** La generación ocurre durante la petición web. Si tu
  servidor o proxy corta las peticiones largas, divide el rango en tramos más pequeños.
- **El aviso indica facturas con errores.** El ZIP contiene el resto; el registro detalla qué
  facturas han fallado y por qué.
- **No se ha podido escribir el archivo ZIP.** Comprueba el espacio en disco y los permisos de
  escritura de `MyFiles`.

## Desarrollo

```
DescargaFacturasZIP/
├── Controller/
│   ├── DescargaFacturasZIP.php          # lógica de generación, descarga y purga
│   └── DescargaRectificativasZIP.php    # variante para rectificativas
├── View/                                # plantillas Twig de ambas pantallas
├── Init.php                             # clase de arranque
└── facturascripts.ini                   # metadatos del plugin
```

Para trabajar sobre el código, clona el repositorio en `Plugins/DescargaFacturasZIP`: el nombre de
la carpeta debe coincidir con el campo `name` de `facturascripts.ini`.

El ZIP instalable se genera a partir de una etiqueta:

```bash
git archive --format=zip --prefix=DescargaFacturasZIP/ -o DescargaFacturasZIP.zip v1.1
```

## Licencia

Distribuido bajo la [GNU General Public License v3.0](LICENSE).
