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
                $this->descargarAction();
                return; // la respuesta es el binario, no renderizamos plantilla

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
     * Ruta de la carpeta donde se guardan los ZIP. La crea si no existe.
     */
    protected function carpetaZips(): string
    {
        $dir = Tools::folder('MyFiles', $this->carpetaNombre());
        if (false === is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        return $dir;
    }

    /**
     * Genera un ZIP con los PDF del rango indicado y lo guarda en disco.
     */
    protected function generarAction(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        if (false === class_exists('\ZipArchive')) {
            Tools::log()->error('La extensión ZipArchive de PHP no está disponible en el servidor.');
            return;
        }

        $desde = (int)$this->request->request->get('desde', 0);
        // "Hasta" vacío => sin tope superior (hasta la última factura).
        $hastaRaw = trim((string)$this->request->request->get('hasta', ''));
        $hasta = $hastaRaw === '' ? 0 : (int)$hastaRaw;

        if ($desde <= 0 || ($hasta > 0 && $hasta < $desde)) {
            Tools::log()->warning('Rango de ID no válido. Revisa los valores "Desde" y "Hasta".');
            return;
        }

        $where = [new DataBaseWhere('idfactura', $desde, '>=')];
        if ($hasta > 0) {
            $where[] = new DataBaseWhere('idfactura', $hasta, '<=');
        }
        $where = array_merge($where, $this->filtrosExtra());
        $facturaModel = new FacturaCliente();
        // limit 0 => devuelve todas las que cumplan el filtro
        $facturas = $facturaModel->all($where, ['idfactura' => 'ASC'], 0, 0);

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

        // Para el nombre, si no había tope usamos el ID de la última factura encontrada.
        $hastaNombre = $hasta > 0 ? $hasta : (int)end($facturas)->idfactura;
        $nombreZip = 'facturas_' . $desde . '-' . $hastaNombre . '_' . date('Ymd-His') . '.zip';
        $zipPath = $this->carpetaZips() . DIRECTORY_SEPARATOR . $nombreZip;

        $zip = new \ZipArchive();
        if (true !== $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
            Tools::log()->error('No se ha podido crear el archivo ZIP.');
            return;
        }

        $usados = [];
        $ok = 0;
        $errores = 0;
        foreach ($facturas as $factura) {
            try {
                $pdfExport = new PDFExport();
                $pdfExport->newDoc($factura->codigo, 0, '');
                $pdfExport->addBusinessDocPage($factura);
                $contenido = $pdfExport->getDoc();

                if (empty($contenido)) {
                    throw new \Exception('PDF vacío');
                }

                $zip->addFromString($this->nombrePdf($factura, $usados), $contenido);
                $ok++;
            } catch (\Throwable $e) {
                $errores++;
                Tools::log()->warning('No se pudo generar el PDF de la factura ' . $factura->codigo . ': ' . $e->getMessage());
            }
        }
        $zip->close();

        if ($ok === 0) {
            // No se añadió ningún PDF: descartamos el ZIP vacío.
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
            Tools::log()->error('No se ha podido generar ningún PDF del rango indicado.');
            return;
        }

        $msg = 'ZIP generado con ' . $ok . ' factura(s): ' . $nombreZip;
        if ($errores > 0) {
            $msg .= ' (' . $errores . ' con errores)';
        }
        Tools::log()->notice($msg);
    }

    /**
     * Envía al navegador un ZIP ya generado.
     */
    protected function descargarAction(): void
    {
        $this->setTemplate(false);

        $ruta = $this->rutaSegura((string)$this->request->query->get('file', ''));
        if ($ruta === '' || false === is_file($ruta)) {
            $this->response->setStatusCode(404);
            $this->response->setContent('Archivo no encontrado.');
            return;
        }

        $this->response->headers->set('Content-Type', 'application/zip');
        $this->response->headers->set('Content-Disposition', 'attachment; filename="' . basename($ruta) . '"');
        $this->response->headers->set('Content-Length', (string)filesize($ruta));
        $this->response->setContent(file_get_contents($ruta));
    }

    /**
     * Elimina un ZIP guardado.
     */
    protected function eliminarAction(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        $ruta = $this->rutaSegura((string)$this->request->request->get('file', ''));
        if ($ruta !== '' && is_file($ruta)) {
            $nombre = basename($ruta);
            unlink($ruta);
            Tools::log()->notice('Archivo eliminado: ' . $nombre);
            return;
        }

        Tools::log()->warning('No se ha encontrado el archivo a eliminar.');
    }

    /**
     * Elimina todos los ZIP guardados.
     */
    protected function eliminarTodosAction(): void
    {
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
     * Borra automáticamente los ZIP que superan los días de retención.
     */
    protected function purgarAntiguos(): void
    {
        $limite = time() - (self::DIAS_RETENCION * 86400);
        $purgados = 0;
        foreach (glob($this->carpetaZips() . DIRECTORY_SEPARATOR . '*.zip') ?: [] as $ruta) {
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
     * Devuelve un nombre de fichero único y seguro: Factura_<año>_<numero>.pdf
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
        $base = 'Factura_' . $limpiar($anio) . '_' . $limpiar($numero);
        $nombre = $base . '.pdf';

        $i = 1;
        while (in_array($nombre, $usados, true)) {
            $nombre = $base . '_' . $i . '.pdf';
            $i++;
        }

        $usados[] = $nombre;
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
