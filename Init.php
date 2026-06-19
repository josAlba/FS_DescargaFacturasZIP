<?php

namespace FacturaScripts\Plugins\DescargaFacturasZIP;

use FacturaScripts\Core\Template\InitClass;

/**
 * Clase de arranque del plugin. FacturaScripts la ejecuta al cargar
 * los plugins (init) y al actualizar/instalar (update).
 */
class Init extends InitClass
{
    public function init(): void
    {
        // Aquí se registrarían extensiones o mods si el plugin los necesitara.
        // Este plugin solo aporta un controlador, por lo que no hay nada que cargar.
    }

    public function update(): void
    {
        // Se ejecuta al instalar o actualizar el plugin.
        // No hay tablas ni datos propios que migrar.
    }

    public function uninstall(): void
    {
        // Se ejecuta al desinstalar el plugin.
        // No borramos los ZIP guardados en MyFiles para no perder datos del usuario.
    }
}
