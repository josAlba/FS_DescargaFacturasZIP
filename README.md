# DescargaFacturasZIP

Plugin para **FacturaScripts 2025** que permite descargar un rango de facturas de
cliente en PDF (un fichero por factura) dentro de un único archivo ZIP.

## Funcionamiento

Añade una nueva opción en el menú **Exportar → Descargar facturas ZIP**. En esa
pantalla se introduce un rango de **ID interno** (`idfactura`, "Desde" y "Hasta")
y al pulsar *Generar ZIP* se crea un PDF por cada factura encontrada en ese rango,
todos comprimidos en un mismo `.zip`.

Los ZIP no se descargan directamente: se **guardan** en `MyFiles/` y se muestran
en una tabla en la misma pantalla, desde la que se pueden **descargar** o
**eliminar**.

El plugin aporta **dos pantallas** en el menú **Exportar**:

- **Descargar facturas ZIP** — todas las facturas de cliente del rango.
- **Descargar rectificativas ZIP** — solo las facturas **rectificativas** del
  rango (las que tienen `idfacturarect`). Sus ZIP se guardan aparte, en
  `MyFiles/DescargaRectificativasZIP/`.

## Instalación

> ⚠️ El nombre de la carpeta del plugin **debe coincidir** con el campo `name`
> del archivo `facturascripts.ini`, es decir, `DescargaFacturasZIP`.

1. Copia este directorio dentro de `Plugins/` de tu instalación, de forma que quede:
   ```
   FacturaScripts/Plugins/DescargaFacturasZIP/
   ```
   (Si el repositorio está clonado con otro nombre de carpeta, renómbrala a
   `DescargaFacturasZIP`.)
2. Entra en **Panel de administración → Plugins**, activa `DescargaFacturasZIP`
   y deja que FacturaScripts reconstruya (se regenera el namespace `Dinamic`).
3. Abre **Exportar → Descargar facturas ZIP**.

También puedes empaquetar la carpeta en un ZIP y subirla desde la propia pantalla
de Plugins de FacturaScripts.

## Estructura

```
DescargaFacturasZIP/
├── facturascripts.ini                     # metadatos del plugin
├── Init.php                               # clase de arranque
├── Controller/DescargaFacturasZIP.php     # genera los PDF y el ZIP
└── View/DescargaFacturasZIP.html.twig     # formulario del rango
```

## Notas técnicas

- Usa `FacturaScripts\Dinamic\Lib\Export\PDFExport` para generar cada PDF (el
  mismo motor que el botón de imprimir de las facturas).
- El rango filtra por `idfactura` (clave primaria), no por el código visible.
- Los ZIP se almacenan en `MyFiles/DescargaFacturasZIP/`. Puedes eliminarlos uno
  a uno o todos a la vez desde la propia pantalla.
- **Purga automática:** al abrir la pantalla se borran los ZIP con más de 30 días
  (constante `DIAS_RETENCION` en el controlador).
- La generación amplía `set_time_limit` y `memory_limit`, y captura errores por
  factura: si una falla, se omite y se sigue con el resto (se informa en el log).
- Requiere la extensión `ZipArchive` de PHP (habitual en cualquier instalación).
- Para rangos muy grandes la generación se hace en memoria; si tu servidor tiene
  poca RAM o un `max_execution_time` bajo, descarga en bloques más pequeños.
