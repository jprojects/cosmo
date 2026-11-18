# Pendiente (Cosmo)

- **Instalar Nebula y Neutron desde Cosmo**: cada una necesita su `bin/cosmo-setup.php` (como Quasar 0.10.0) y
  añadirla en `AppTemplates::PROVISIONABLE` / `PROVISION_MIN`.
- **Log revisado** (idea, no confirmada): marcar el log de una instalación como revisado hasta una hora, para que el
  aviso de errores de las últimas 24 h desaparezca al momento cuando ya se ha solucionado.
- **Sincronizaciones, siguientes pasos**: integrar `SyncLogger` en la web piloto (ecommerce ↔ FactuSOL) y luego en
  Campaign Monitor y 2–3 webs más; probar «Explicar error» con una clave real de la API de Claude; decidir si se da acceso
  de solo lectura a clientes limitado a sus webs y si el acceso va con AFI Login; herramienta del MCP para consultar
  ejecuciones y alertas desde Claude Code.
