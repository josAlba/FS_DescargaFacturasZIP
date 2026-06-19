<?php

namespace FacturaScripts\Plugins\DescargaFacturasZIP\Controller;

use FacturaScripts\Core\Base\DataBase\DataBaseWhere;

/**
 * Igual que DescargaFacturasZIP pero limitado a las facturas rectificativas
 * (facturas de cliente que rectifican a otra, es decir con idfacturarect).
 *
 * Reutiliza toda la lógica del controlador base y solo cambia el filtro,
 * la carpeta de almacenamiento y los textos del menú.
 */
class DescargaRectificativasZIP extends DescargaFacturasZIP
{
    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'exportar';
        $data['title'] = 'Descargar rectificativas ZIP';
        $data['icon'] = 'fas fa-file-invoice';
        return $data;
    }

    /**
     * Guarda los ZIP en su propia carpeta para no mezclarlos con los normales.
     */
    protected function carpetaNombre(): string
    {
        return 'DescargaRectificativasZIP';
    }

    /**
     * Solo facturas rectificativas: las que rectifican a otra factura.
     *
     * @return DataBaseWhere[]
     */
    protected function filtrosExtra(): array
    {
        return [
            new DataBaseWhere('idfacturarect', null, 'IS NOT'),
        ];
    }
}
