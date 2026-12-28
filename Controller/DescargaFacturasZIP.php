<?php

namespace FacturaScripts\Plugins\DescargaFacturasZIP\Controller;

use FacturaScripts\Core\Base\Controller;
use FacturaScripts\Core\Base\DataBase\DataBaseWhere;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Lib\Export\PDFExport;
use FacturaScripts\Dinamic\Model\FacturaCliente;

/**
 * Controlador que genera, lista, descarga y elimina archivos ZIP con un PDF
 * por cada factura de cliente dentro de un rango de ID interno (idfactura).
 *
 * Los ZIP se guardan en MyFiles/DescargaFacturasZIP para poder consultarlos
 * y eliminarlos más tarde. Los más antiguos se purgan automáticamente.
 */
class DescargaFacturasZIP extends Controller
{
    /**
     * Días que se conserva un ZIP antes de purgarse automáticamente.
     */
    const DIAS_RETENCION = 30;

    /**
     * Facturas que se procesan en cada bloque. Al terminar cada bloque se vuelca
     * el ZIP a disco, para que el consumo de memoria no crezca con el rango.
     */
    const FACTURAS_POR_BLOQUE = 200;

    /**
     * Listado de archivos ZIP guardados, para mostrar en la plantilla.
     *
     * @var array
     */
    public $ficheros = [];

    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'exportar';
        $data['title'] = 'Descargar facturas ZIP';
        $data['icon'] = 'fas fa-file-archive';
        return $data;
    }

    public function privateCore(&$response, $user, $permissions)
    {
        parent::privateCore($response, $user, $permissions);

        $action = $this->request->request->get('action', $this->request->query->get('action', ''));
        switch ($action) {
            case 'generar':
                $this->generarAction();
                break;

            case 'descargar':
                if ($this->descargarAction()) {
                    return; // la respuesta es el binario, no renderizamos plantilla
                }
                break;

            case 'eliminar':
                $this->eliminarAction();
                break;

            case 'eliminar-todos':
                $this->eliminarTodosAction();
                break;
        }

        $this->purgarAntiguos();
        $this->cargarListado();
    }

    /**
     * Nombre de la subcarpeta dentro de MyFiles donde se guardan los ZIP.
     * Las clases hijas la sobreescriben para no mezclar archivos.
     */
    protected function carpetaNombre(): string
    {
        return 'DescargaFacturasZIP';
    }

    /**
     * Filtros adicionales sobre las facturas. La pantalla normal excluye las
     * rectificativas; la hija de rectificativas sobreescribe este método.
     *
     * @return DataBaseWhere[]
     */
    protected function filtrosExtra(): array
    {
        // Solo facturas "normales": las que NO rectifican a otra.
        return [
            new DataBaseWhere('idfacturarect', null, 'IS'),
        ];
    }

    /**
     * Filtro de propietario, con el mismo criterio que los listados del núcleo:
     * si el usuario solo puede ver sus datos, se limita a las facturas creadas
     * por él, las que no tienen usuario y las de su agente.
     *
     * @return DataBaseWhere[]
     */
    protected function filtroPropietario(): array
    {
        if (false === $this->permissions->onlyOwnerData) {
            return [];
        }

        // DataBaseWhere agrupa los OR entre paréntesis
        $where = [
            new DataBaseWhere('nick', $this->user->nick),
            new DataBaseWhere('nick', null, 'IS', 'OR'),
        ];
        if ($this->user->codagente) {
            $where[] = new DataBaseWhere('codagente', $this->user->codagente, '=', 'OR');
        }
        return $where;
    }

    /**
     * Ruta de la carpeta donde se guardan los ZIP. La crea si no existe.
     *
     * Los usuarios que solo pueden ver sus datos trabajan en una subcarpeta
     * propia, para que no accedan a los ZIP generados por los demás.
     */
    protected function carpetaZips(): string
    {
        $dir = Tools::folder('MyFiles', $this->carpetaNombre());
        if ($this->permissions->onlyOwnerData) {
            $dir .= DIRECTORY_SEPARATOR . 'usuario_' . preg_replace('/[^\w.+\-]/', '_', $this->user->nick);
        }

        Tools::folderCheckOrCreate($dir);
        return $dir;
    }

    /**
     * Convierte un ID recibido del formulario a entero positivo, o null si no es válido.
     */
    protected function leerId(string $valor): ?int
    {
        $id = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    /**
     * Genera un ZIP con los PDF del rango indicado y lo guarda en disco.
     */
    protected function generarAction(): void
    {
        if (false === $this->permissions->allowExport) {
            Tools::log()->warning('no-print-permission');
            return;
        }

        if (false === $this->validateFormToken()) {
            return;
        }

        if (false === class_exists('\ZipArchive')) {
            Tools::log()->error('La extensión ZipArchive de PHP no está disponible en el servidor.');
            return;
        }

        $desde = $this->leerId(trim((string)$this->request->request->get('desde', '')));
        // "Hasta" vacío => sin tope superior (hasta la última factura).
        $hastaRaw = trim((string)$this->request->request->get('hasta', ''));
        $hasta = $hastaRaw === '' ? null : $this->leerId($hastaRaw);

        if ($desde === null
            || ($hastaRaw !== '' && $hasta === null)
            || ($hasta !== null && $hasta < $desde)) {
            Tools::log()->warning('Rango de ID no válido. Revisa los valores "Desde" y "Hasta".');
            return;
        }

        $facturas = $this->cargarBloque($desde, $hasta);
        if (empty($facturas)) {
            Tools::log()->warning('No se han encontrado facturas de cliente en ese rango de ID.');
            return;
        }

        // Un rango grande puede tardar y consumir memoria: ampliamos límites.
        @set_time_limit(0);
        if (false !== stripos((string)ini_get('memory_limit'), 'M')
            && (int)ini_get('memory_limit') < 512) {
            @ini_set('memory_limit', '512M');
        }

        // Trabajamos sobre un archivo temporal y solo lo publicamos si termina bien.
        $carpeta = $this->carpetaZips() . DIRECTORY_SEPARATOR;
        $tmpPath = $carpeta . uniqid('zip_', true) . '.tmp';

        $usados = [];
        $ok = 0;
        $errores = 0;
        $ultimoId = $desde;
        while (false === empty($facturas)) {
            $anadidas = $this->anadirBloque($tmpPath, $facturas, $usados, $errores);
            if ($anadidas === null) {
                if (is_file($tmpPath)) {
                    unlink($tmpPath);
                }
                Tools::log()->error('No se ha podido escribir el archivo ZIP. Comprueba el espacio en disco y los permisos de MyFiles.');
                return;
            }

            $ok += $anadidas;
            $ultimoId = (int)end($facturas)->idfactura;
            $facturas = $this->cargarBloque($ultimoId + 1, $hasta);
        }

        if ($ok === 0) {
            Tools::log()->error('No se ha podido generar ningún PDF del rango indicado.');
            return;
        }

        // Para el nombre, si no había tope usamos el ID de la última factura encontrada.
        $nombreZip = 'facturas_' . $desde . '-' . ($hasta ?? $ultimoId) . '_' . date('Ymd-His') . '.zip';
        if (false === rename($tmpPath, $carpeta . $nombreZip)) {
            unlink($tmpPath);
            Tools::log()->error('No se ha podido guardar el archivo ZIP.');
            return;
        }

        $msg = 'ZIP generado con ' . $ok . ' factura(s): ' . $nombreZip;
        if ($errores > 0) {
            $msg .= ' (' . $errores . ' con errores)';
        }
        Tools::log()->notice($msg);
    }

    /**
     * Devuelve el siguiente bloque de facturas del rango, ordenadas por ID.
     *
     * @return FacturaCliente[]
     */
    protected function cargarBloque(int $desde, ?int $hasta): array
    {
        $where = [new DataBaseWhere('idfactura', $desde, '>=')];
        if ($hasta !== null) {
            $where[] = new DataBaseWhere('idfactura', $hasta, '<=');
        }
        $where = array_merge($where, $this->filtrosExtra(), $this->filtroPropietario());

        $facturaModel = new FacturaCliente();
        return $facturaModel->all($where, ['idfactura' => 'ASC'], 0, self::FACTURAS_POR_BLOQUE);
    }

    /**
     * Añade al ZIP un PDF por cada factura del bloque y lo vuelca a disco.
     *
     * @return int|null número de PDF añadidos, o null si no se pudo escribir el ZIP
     */
    protected function anadirBloque(string $zipPath, array $facturas, array &$usados, int &$errores): ?int
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($zipPath, \ZipArchive::CREATE)) {
            return null;
        }

        $ok = 0;
        foreach ($facturas as $factura) {
            try {
                $contenido = $this->generarPdf($factura);
            } catch (\Throwable $e) {
                $errores++;
                Tools::log()->warning('No se pudo generar el PDF de la factura ' . $factura->codigo . ': ' . $e->getMessage());
                continue;
            }

            if (false === $zip->addFromString($this->nombrePdf($factura, $usados), $contenido)) {
                $zip->unchangeAll();
                @$zip->close();
                return null;
            }
            $ok++;
        }

        // Es close() quien escribe en disco: si falla, el ZIP no es válido.
        return @$zip->close() ? $ok : null;
    }

    /**
     * Genera el PDF de una factura en el idioma del cliente, igual que hace
     * el botón de imprimir de la propia factura.
     */
    protected function generarPdf($factura): string
    {
        $pdfExport = new PDFExport();
        $pdfExport->newDoc($factura->codigo, 0, $factura->getSubject()->langcode ?? '');
        $pdfExport->addBusinessDocPage($factura);

        $contenido = (string)$pdfExport->getDoc();
        if ($contenido === '') {
            throw new \Exception('PDF vacío');
        }
        return $contenido;
    }

    /**
     * Envía al navegador un ZIP ya generado.
     *
     * @return bool false si no hay permiso y se debe mostrar la pantalla
     */
    protected function descargarAction(): bool
    {
        if (false === $this->permissions->allowExport) {
            Tools::log()->warning('no-print-permission');
            return false;
        }

        $this->setTemplate(false);

        $ruta = $this->rutaSegura((string)$this->request->query->get('file', ''));
        if ($ruta === '' || false === is_file($ruta)) {
            $this->response->setHttpCode(404);
            $this->response->setContent('Archivo no encontrado.');
            return true;
        }

        // Sin buffers de salida el archivo se envía por partes, sin cargarlo en memoria.
        while (ob_get_level() > 0 && @ob_end_clean()) {
            continue;
        }

        // download() ya envía cabeceras y contenido: evitamos un segundo envío.
        $this->response->download($ruta, basename($ruta));
        $this->response->disableSend();
        return true;
    }

    /**
     * Elimina un ZIP guardado.
     */
    protected function eliminarAction(): void
    {
        if (false === $this->permissions->allowDelete) {
            Tools::log()->warning('not-allowed-delete');
            return;
        }

        if (false === $this->validateFormToken()) {
            return;
        }

        $ruta = $this->rutaSegura((string)$this->request->request->get('file', ''));
        if ($ruta !== '' && is_file($ruta)) {
            $nombre = basename($ruta);
            if (unlink($ruta)) {
                Tools::log()->notice('Archivo eliminado: ' . $nombre);
            } else {
                Tools::log()->error('No se ha podido eliminar el archivo: ' . $nombre);
            }
            return;
        }

        Tools::log()->warning('No se ha encontrado el archivo a eliminar.');
    }

    /**
     * Elimina todos los ZIP guardados.
     */
    protected function eliminarTodosAction(): void
    {
        if (false === $this->permissions->allowDelete) {
            Tools::log()->warning('not-allowed-delete');
            return;
        }

        if (false === $this->validateFormToken()) {
            return;
        }

        $total = 0;
        foreach (glob($this->carpetaZips() . DIRECTORY_SEPARATOR . '*.zip') ?: [] as $ruta) {
            if (unlink($ruta)) {
                $total++;
            }
        }

        Tools::log()->notice('Se han eliminado ' . $total . ' archivo(s).');
    }

    /**
     * Borra automáticamente los ZIP que superan los días de retención, tanto los
     * comunes como los de las subcarpetas de usuario, y los temporales huérfanos.
     */
    protected function purgarAntiguos(): void
    {
        $base = Tools::folder('MyFiles', $this->carpetaNombre()) . DIRECTORY_SEPARATOR;
        $subcarpetas = $base . 'usuario_*' . DIRECTORY_SEPARATOR;

        // Un temporal de más de un día es de una generación interrumpida.
        foreach (array_merge(glob($base . '*.tmp') ?: [], glob($subcarpetas . '*.tmp') ?: []) as $ruta) {
            if (filemtime($ruta) < time() - 86400) {
                @unlink($ruta);
            }
        }

        $limite = time() - (self::DIAS_RETENCION * 86400);
        $purgados = 0;
        foreach (array_merge(glob($base . '*.zip') ?: [], glob($subcarpetas . '*.zip') ?: []) as $ruta) {
            if (filemtime($ruta) < $limite && unlink($ruta)) {
                $purgados++;
            }
        }

        if ($purgados > 0) {
            Tools::log()->notice('Purga automática: ' . $purgados . ' archivo(s) con más de ' . self::DIAS_RETENCION . ' días.');
        }
    }

    /**
     * Carga el listado de ZIP guardados, ordenado por fecha descendente.
     */
    protected function cargarListado(): void
    {
        $this->ficheros = [];
        $patron = $this->carpetaZips() . DIRECTORY_SEPARATOR . '*.zip';
        foreach (glob($patron) ?: [] as $ruta) {
            $mtime = filemtime($ruta);
            $this->ficheros[] = [
                'nombre' => basename($ruta),
                'tam' => $this->formatTam((int)filesize($ruta)),
                'fecha' => date('d-m-Y H:i', $mtime),
                'num' => $this->contarPdf($ruta),
                'mtime' => $mtime,
            ];
        }

        usort($this->ficheros, function ($a, $b) {
            return $b['mtime'] <=> $a['mtime'];
        });
    }

    /**
     * Devuelve cuántos ficheros contiene un ZIP (0 si no se puede leer).
     */
    protected function contarPdf(string $ruta): int
    {
        if (false === class_exists('\ZipArchive')) {
            return 0;
        }

        $zip = new \ZipArchive();
        if (true !== $zip->open($ruta)) {
            return 0;
        }
        $num = $zip->numFiles;
        $zip->close();
        return $num;
    }

    /**
     * Valida un nombre de archivo recibido y devuelve su ruta absoluta dentro
     * de la carpeta de ZIP, o cadena vacía si no es válido (evita path traversal).
     */
    protected function rutaSegura(string $file): string
    {
        $nombre = basename($file);
        if ($nombre === '' || substr($nombre, -4) !== '.zip') {
            return '';
        }
        return $this->carpetaZips() . DIRECTORY_SEPARATOR . $nombre;
    }

    /**
     * Devuelve un nombre de fichero único y seguro:
     * Factura_<ejercicio>_<serie>_<numero>.pdf
     *
     * La serie es necesaria porque cada una lleva su propia numeración.
     */
    protected function nombrePdf($factura, array &$usados): string
    {
        // Año: usamos el ejercicio; si no, el año de la fecha; si no, el actual.
        $anio = (string)$factura->codejercicio;
        if ($anio === '' && preg_match('/(\d{4})/', (string)$factura->fecha, $m)) {
            $anio = $m[1];
        }
        if ($anio === '') {
            $anio = date('Y');
        }

        $numero = (string)$factura->numero ?: ('id' . $factura->idfactura);

        $limpiar = function ($txt) {
            return preg_replace('/[^A-Za-z0-9_\-]/', '_', $txt);
        };
        $base = 'Factura_' . $limpiar($anio) . '_' . $limpiar((string)$factura->codserie) . '_' . $limpiar($numero);
        $nombre = $base . '.pdf';

        $i = 1;
        while (isset($usados[$nombre])) {
            $nombre = $base . '_' . $i . '.pdf';
            $i++;
        }

        $usados[$nombre] = true;
        return $nombre;
    }

    /**
     * Formatea un tamaño en bytes a una cadena legible.
     */
    protected function formatTam(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }
}
