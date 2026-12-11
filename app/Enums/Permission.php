<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Contracts\HasLabel;

/**
 * Catálogo de permisos del sistema (fuente: docs/MATRIZ_RBAC.md).
 *
 * Formato de la key: `modulo.accion`. En los módulos con dueño (cotizaciones, pedidos,
 * desarrollo de pinturas) no existe `view` a secas: `view_own` ve los registros propios
 * y `view_all` los de todos.
 */
enum Permission: string implements HasLabel
{
    // Dashboard
    case DashboardView = 'dashboard.view';

    // Usuarios
    case UsersView = 'users.view';
    case UsersCreate = 'users.create';
    case UsersEdit = 'users.edit';
    case UsersDelete = 'users.delete';
    case UsersManageRoles = 'users.manage_roles';

    // Roles
    case RolesView = 'roles.view';
    case RolesCreate = 'roles.create';
    case RolesEdit = 'roles.edit';
    case RolesDelete = 'roles.delete';

    // Auditoría
    case AuditLogsView = 'audit_logs.view';

    // Catálogos
    case CatalogsView = 'catalogs.view';
    case CatalogsCreate = 'catalogs.create';
    case CatalogsEdit = 'catalogs.edit';
    case CatalogsDelete = 'catalogs.delete';
    case SuppliersManage = 'suppliers.manage';

    // Productos
    case ProductsView = 'products.view';
    case ProductsCreate = 'products.create';
    case ProductsEdit = 'products.edit';
    case ProductsDeactivate = 'products.deactivate';
    case ProductsDelete = 'products.delete';
    case ProductsManageVariants = 'products.manage_variants';
    case ProductsManageDocuments = 'products.manage_documents';
    case ProductsDownloadDocuments = 'products.download_documents';

    // Costos
    case CostsView = 'costs.view';
    case CostsUpdate = 'costs.update';

    // Fórmulas
    case FormulasView = 'formulas.view';
    case FormulasCreate = 'formulas.create';
    case FormulasEdit = 'formulas.edit';
    case FormulasActivate = 'formulas.activate';
    case FormulasDelete = 'formulas.delete';

    // Materias primas
    case RawMaterialsView = 'raw_materials.view';
    case RawMaterialsCreate = 'raw_materials.create';
    case RawMaterialsEdit = 'raw_materials.edit';
    case RawMaterialsDeactivate = 'raw_materials.deactivate';
    case RawMaterialsReactivate = 'raw_materials.reactivate';
    case RawMaterialsDelete = 'raw_materials.delete';
    case RawMaterialsReceiveSicoqAlerts = 'raw_materials.receive_sicoq_alerts';

    // Órdenes de producción
    case ProductionOrdersView = 'production_orders.view';
    case ProductionOrdersCreate = 'production_orders.create';
    case ProductionOrdersOperate = 'production_orders.operate';
    case ProductionOrdersSubmitForReview = 'production_orders.submit_for_review';
    case ProductionOrdersRejectReview = 'production_orders.reject_review';
    case ProductionOrdersComplete = 'production_orders.complete';
    case ProductionOrdersCancel = 'production_orders.cancel';
    case ProductionOrdersExport = 'production_orders.export';
    case ProductionOrdersPrintLabels = 'production_orders.print_labels';

    // Saldos de producción
    case ProductionRemnantsView = 'production_remnants.view';
    case ProductionRemnantsAdjust = 'production_remnants.adjust';

    // Termoencogido
    case ShrinkWrapsView = 'shrink_wraps.view';
    case ShrinkWrapsCreate = 'shrink_wraps.create';
    case ShrinkWrapTypesManage = 'shrink_wrap_types.manage';

    // Movimientos de materia prima
    case InventoryMovementsView = 'inventory_movements.view';
    case InventoryMovementsCreate = 'inventory_movements.create';

    // Inventario de producto terminado
    case FinishedInventoryView = 'finished_inventory.view';
    case FinishedInventoryMovementsView = 'finished_inventory_movements.view';
    case FinishedInventoryMovementsCreate = 'finished_inventory_movements.create';

    // Cotizaciones
    case QuotationsViewOwn = 'quotations.view_own';
    case QuotationsViewAll = 'quotations.view_all';
    case QuotationsCreate = 'quotations.create';
    case QuotationsEdit = 'quotations.edit';
    case QuotationsUpdateStatus = 'quotations.update_status';
    case QuotationsConvertToOrder = 'quotations.convert_to_order';
    case QuotationsExportPdf = 'quotations.export_pdf';

    // Pedidos de venta
    case SalesOrdersViewOwn = 'sales_orders.view_own';
    case SalesOrdersViewAll = 'sales_orders.view_all';
    case SalesOrdersCreate = 'sales_orders.create';
    case SalesOrdersEdit = 'sales_orders.edit';
    case SalesOrdersEditOwn = 'sales_orders.edit_own';
    case SalesOrdersUpdateStatus = 'sales_orders.update_status';
    case SalesOrdersApprove = 'sales_orders.approve';
    case SalesOrdersReceiveApprovalRequests = 'sales_orders.receive_approval_requests';

    // Clientes
    case ClientsView = 'clients.view';
    case ClientsCreate = 'clients.create';
    case ClientsEdit = 'clients.edit';
    case ClientsDeactivate = 'clients.deactivate';
    case ClientsDelete = 'clients.delete';

    // Listas de precios
    case PriceListsView = 'price_lists.view';

    // Desarrollo de pinturas
    case PaintDevelopmentRequestsViewOwn = 'paint_development_requests.view_own';
    case PaintDevelopmentRequestsViewAll = 'paint_development_requests.view_all';
    case PaintDevelopmentRequestsCreate = 'paint_development_requests.create';
    case PaintDevelopmentRequestsEdit = 'paint_development_requests.edit';
    case PaintDevelopmentRequestsSubmit = 'paint_development_requests.submit';
    case PaintDevelopmentRequestsUpdateStatus = 'paint_development_requests.update_status';
    case PaintDevelopmentRequestsExportPdf = 'paint_development_requests.export_pdf';

    // Alertas
    case AlertsView = 'alerts.view';
    case AlertsResolve = 'alerts.resolve';

    // Códigos QR
    case QrCodesView = 'qr_codes.view';
    case QrCodesUpdate = 'qr_codes.update';
    case QrCodesManageDocuments = 'qr_codes.manage_documents';

    // Bodegas
    case WarehousesView = 'warehouses.view';
    case WarehousesViewAll = 'warehouses.view_all';
    case WarehousesCreate = 'warehouses.create';
    case WarehousesEdit = 'warehouses.edit';
    case WarehousesAssignUsers = 'warehouses.assign_users';
    case WarehousesDelete = 'warehouses.delete';

    public function label(): string
    {
        return match ($this) {
            self::DashboardView => __('Ver el dashboard'),
            self::UsersView => __('Ver usuarios'),
            self::UsersCreate => __('Crear usuarios'),
            self::UsersEdit => __('Editar usuarios'),
            self::UsersDelete => __('Eliminar usuarios'),
            self::UsersManageRoles => __('Asignar roles a usuarios'),
            self::RolesView => __('Ver roles'),
            self::RolesCreate => __('Crear roles'),
            self::RolesEdit => __('Editar roles y sus permisos'),
            self::RolesDelete => __('Eliminar roles'),
            self::AuditLogsView => __('Ver la auditoría'),
            self::CatalogsView => __('Ver catálogos'),
            self::CatalogsCreate => __('Crear valores de catálogo'),
            self::CatalogsEdit => __('Editar valores de catálogo'),
            self::CatalogsDelete => __('Eliminar valores de catálogo'),
            self::SuppliersManage => __('Gestionar proveedores'),
            self::ProductsView => __('Ver productos'),
            self::ProductsCreate => __('Crear productos'),
            self::ProductsEdit => __('Editar productos'),
            self::ProductsDeactivate => __('Desactivar productos'),
            self::ProductsDelete => __('Eliminar productos'),
            self::ProductsManageVariants => __('Gestionar presentaciones'),
            self::ProductsManageDocuments => __('Gestionar documentos de producto'),
            self::ProductsDownloadDocuments => __('Descargar documentos de producto'),
            self::CostsView => __('Ver costos'),
            self::CostsUpdate => __('Modificar márgenes y parámetros de costo'),
            self::FormulasView => __('Ver fórmulas'),
            self::FormulasCreate => __('Crear fórmulas'),
            self::FormulasEdit => __('Editar fórmulas'),
            self::FormulasActivate => __('Activar y desactivar fórmulas, y elegir la de referencia de precio'),
            self::FormulasDelete => __('Eliminar fórmulas'),
            self::RawMaterialsView => __('Ver materias primas'),
            self::RawMaterialsCreate => __('Crear materias primas'),
            self::RawMaterialsEdit => __('Editar materias primas'),
            self::RawMaterialsDeactivate => __('Desactivar materias primas'),
            self::RawMaterialsReactivate => __('Reactivar materias primas'),
            self::RawMaterialsDelete => __('Eliminar materias primas'),
            self::RawMaterialsReceiveSicoqAlerts => __('Recibir avisos de SICOQ (sustancias controladas)'),
            self::ProductionOrdersView => __('Ver órdenes de producción'),
            self::ProductionOrdersCreate => __('Crear órdenes de producción'),
            self::ProductionOrdersOperate => __('Operar órdenes de producción'),
            self::ProductionOrdersSubmitForReview => __('Enviar órdenes a revisión'),
            self::ProductionOrdersRejectReview => __('Rechazar revisiones de órdenes'),
            self::ProductionOrdersComplete => __('Completar órdenes de producción'),
            self::ProductionOrdersCancel => __('Cancelar órdenes de producción'),
            self::ProductionOrdersExport => __('Exportar órdenes de producción'),
            self::ProductionOrdersPrintLabels => __('Imprimir estampitas de lote'),
            self::ProductionRemnantsView => __('Ver saldos de producción'),
            self::ProductionRemnantsAdjust => __('Ajustar saldos'),
            self::ShrinkWrapsView => __('Ver termoencogidos'),
            self::ShrinkWrapsCreate => __('Registrar termoencogido'),
            self::ShrinkWrapTypesManage => __('Gestionar tipos de termoencogido'),
            self::InventoryMovementsView => __('Ver movimientos de materia prima'),
            self::InventoryMovementsCreate => __('Registrar movimientos de materia prima'),
            self::FinishedInventoryView => __('Ver inventario de producto terminado'),
            self::FinishedInventoryMovementsView => __('Ver movimientos de producto terminado'),
            self::FinishedInventoryMovementsCreate => __('Registrar movimientos de producto terminado'),
            self::QuotationsViewOwn => __('Ver cotizaciones propias'),
            self::QuotationsViewAll => __('Ver todas las cotizaciones'),
            self::QuotationsCreate => __('Crear cotizaciones'),
            self::QuotationsEdit => __('Editar cotizaciones'),
            self::QuotationsUpdateStatus => __('Cambiar el estado de cotizaciones'),
            self::QuotationsConvertToOrder => __('Convertir cotizaciones en pedido'),
            self::QuotationsExportPdf => __('Exportar cotizaciones a PDF'),
            self::SalesOrdersViewOwn => __('Ver pedidos propios'),
            self::SalesOrdersViewAll => __('Ver todos los pedidos'),
            self::SalesOrdersCreate => __('Crear pedidos'),
            self::SalesOrdersEdit => __('Editar pedidos'),
            self::SalesOrdersEditOwn => __('Editar mis pedidos antes de la aprobación'),
            self::SalesOrdersUpdateStatus => __('Cambiar el estado de pedidos'),
            self::SalesOrdersApprove => __('Aprobar pedidos'),
            self::SalesOrdersReceiveApprovalRequests => __('Recibir avisos de pedidos por aprobar'),
            self::ClientsView => __('Ver clientes'),
            self::ClientsCreate => __('Crear clientes'),
            self::ClientsEdit => __('Editar clientes'),
            self::ClientsDeactivate => __('Desactivar clientes'),
            self::ClientsDelete => __('Eliminar clientes'),
            self::PriceListsView => __('Ver listas de precios'),
            self::PaintDevelopmentRequestsViewOwn => __('Ver solicitudes de desarrollo propias'),
            self::PaintDevelopmentRequestsViewAll => __('Ver todas las solicitudes de desarrollo'),
            self::PaintDevelopmentRequestsCreate => __('Crear solicitudes de desarrollo'),
            self::PaintDevelopmentRequestsEdit => __('Editar solicitudes de desarrollo'),
            self::PaintDevelopmentRequestsSubmit => __('Enviar solicitudes de desarrollo'),
            self::PaintDevelopmentRequestsUpdateStatus => __('Revisar solicitudes de desarrollo'),
            self::PaintDevelopmentRequestsExportPdf => __('Exportar solicitudes de desarrollo a PDF'),
            self::AlertsView => __('Ver alertas'),
            self::AlertsResolve => __('Resolver alertas'),
            self::QrCodesView => __('Ver códigos QR'),
            self::QrCodesUpdate => __('Editar códigos QR'),
            self::QrCodesManageDocuments => __('Subir y eliminar certificados de calidad'),
            self::WarehousesView => __('Ver bodegas asignadas'),
            self::WarehousesViewAll => __('Ver todas las bodegas'),
            self::WarehousesCreate => __('Crear bodegas'),
            self::WarehousesEdit => __('Editar bodegas'),
            self::WarehousesAssignUsers => __('Asignar usuarios a bodegas'),
            self::WarehousesDelete => __('Eliminar bodegas'),
        };
    }

    public function module(): PermissionModule
    {
        return match ($this) {
            self::DashboardView => PermissionModule::Dashboard,
            self::UsersView,
            self::UsersCreate,
            self::UsersEdit,
            self::UsersDelete,
            self::UsersManageRoles => PermissionModule::Users,
            self::RolesView,
            self::RolesCreate,
            self::RolesEdit,
            self::RolesDelete => PermissionModule::Roles,
            self::AuditLogsView => PermissionModule::AuditLogs,
            self::CatalogsView,
            self::CatalogsCreate,
            self::CatalogsEdit,
            self::CatalogsDelete,
            self::SuppliersManage => PermissionModule::Catalogs,
            self::ProductsView,
            self::ProductsCreate,
            self::ProductsEdit,
            self::ProductsDeactivate,
            self::ProductsDelete,
            self::ProductsManageVariants,
            self::ProductsManageDocuments,
            self::ProductsDownloadDocuments => PermissionModule::Products,
            self::CostsView,
            self::CostsUpdate => PermissionModule::Costs,
            self::FormulasView,
            self::FormulasCreate,
            self::FormulasEdit,
            self::FormulasActivate,
            self::FormulasDelete => PermissionModule::Formulas,
            self::RawMaterialsView,
            self::RawMaterialsCreate,
            self::RawMaterialsEdit,
            self::RawMaterialsDeactivate,
            self::RawMaterialsReactivate,
            self::RawMaterialsDelete,
            self::RawMaterialsReceiveSicoqAlerts => PermissionModule::RawMaterials,
            self::ProductionOrdersView,
            self::ProductionOrdersCreate,
            self::ProductionOrdersOperate,
            self::ProductionOrdersSubmitForReview,
            self::ProductionOrdersRejectReview,
            self::ProductionOrdersComplete,
            self::ProductionOrdersCancel,
            self::ProductionOrdersExport,
            self::ProductionOrdersPrintLabels => PermissionModule::ProductionOrders,
            self::ProductionRemnantsView,
            self::ProductionRemnantsAdjust => PermissionModule::ProductionRemnants,
            self::ShrinkWrapsView,
            self::ShrinkWrapsCreate,
            self::ShrinkWrapTypesManage => PermissionModule::ShrinkWraps,
            self::InventoryMovementsView,
            self::InventoryMovementsCreate => PermissionModule::InventoryMovements,
            self::FinishedInventoryView,
            self::FinishedInventoryMovementsView,
            self::FinishedInventoryMovementsCreate => PermissionModule::FinishedInventory,
            self::QuotationsViewOwn,
            self::QuotationsViewAll,
            self::QuotationsCreate,
            self::QuotationsEdit,
            self::QuotationsUpdateStatus,
            self::QuotationsConvertToOrder,
            self::QuotationsExportPdf => PermissionModule::Quotations,
            self::SalesOrdersViewOwn,
            self::SalesOrdersViewAll,
            self::SalesOrdersCreate,
            self::SalesOrdersEdit,
            self::SalesOrdersEditOwn,
            self::SalesOrdersUpdateStatus,
            self::SalesOrdersApprove,
            self::SalesOrdersReceiveApprovalRequests => PermissionModule::SalesOrders,
            self::ClientsView,
            self::ClientsCreate,
            self::ClientsEdit,
            self::ClientsDeactivate,
            self::ClientsDelete => PermissionModule::Clients,
            self::PriceListsView => PermissionModule::PriceLists,
            self::PaintDevelopmentRequestsViewOwn,
            self::PaintDevelopmentRequestsViewAll,
            self::PaintDevelopmentRequestsCreate,
            self::PaintDevelopmentRequestsEdit,
            self::PaintDevelopmentRequestsSubmit,
            self::PaintDevelopmentRequestsUpdateStatus,
            self::PaintDevelopmentRequestsExportPdf => PermissionModule::PaintDevelopmentRequests,
            self::AlertsView,
            self::AlertsResolve => PermissionModule::Alerts,
            self::QrCodesView,
            self::QrCodesUpdate,
            self::QrCodesManageDocuments => PermissionModule::QrCodes,
            self::WarehousesView,
            self::WarehousesViewAll,
            self::WarehousesCreate,
            self::WarehousesEdit,
            self::WarehousesAssignUsers,
            self::WarehousesDelete => PermissionModule::Warehouses,
        };
    }

    /**
     * Permisos reservados a SuperAdmin: un rol creado desde la UI nunca puede tenerlos (docs/MATRIZ_RBAC.md §8.2).
     */
    public function isReserved(): bool
    {
        return match ($this) {
            self::RolesView,
            self::RolesCreate,
            self::RolesEdit,
            self::RolesDelete,
            self::AuditLogsView,
            self::CatalogsCreate,
            self::CatalogsEdit,
            self::CatalogsDelete,
            self::UsersDelete,
            self::ProductsDelete,
            self::FormulasDelete,
            self::RawMaterialsDelete,
            self::WarehousesDelete => true,
            default => false,
        };
    }

    /**
     * Permisos que solo eligen a quién le llega un aviso: no abren ninguna pantalla ni permiten ninguna acción.
     *
     * `User::holdsAllPermissions` no los cuenta, así Admin gestiona y asigna el rol de quien los tiene sin recibir él
     * esos avisos (docs/MATRIZ_RBAC.md §8.10). Sin `default`: cada permiso nuevo decide aquí si lo es.
     */
    public function isRecipientOnly(): bool
    {
        return match ($this) {
            self::SalesOrdersReceiveApprovalRequests => true,
            // Da acceso a un tipo de alerta (cantidades y saldos de sustancias controladas): la regla contra la
            // escalada sí lo cuenta.
            self::RawMaterialsReceiveSicoqAlerts => false,
            self::DashboardView,
            self::UsersView,
            self::UsersCreate,
            self::UsersEdit,
            self::UsersDelete,
            self::UsersManageRoles,
            self::RolesView,
            self::RolesCreate,
            self::RolesEdit,
            self::RolesDelete,
            self::AuditLogsView,
            self::CatalogsView,
            self::CatalogsCreate,
            self::CatalogsEdit,
            self::CatalogsDelete,
            self::SuppliersManage,
            self::ProductsView,
            self::ProductsCreate,
            self::ProductsEdit,
            self::ProductsDeactivate,
            self::ProductsDelete,
            self::ProductsManageVariants,
            self::ProductsManageDocuments,
            self::ProductsDownloadDocuments,
            self::CostsView,
            self::CostsUpdate,
            self::FormulasView,
            self::FormulasCreate,
            self::FormulasEdit,
            self::FormulasActivate,
            self::FormulasDelete,
            self::RawMaterialsView,
            self::RawMaterialsCreate,
            self::RawMaterialsEdit,
            self::RawMaterialsDeactivate,
            self::RawMaterialsReactivate,
            self::RawMaterialsDelete,
            self::ProductionOrdersView,
            self::ProductionOrdersCreate,
            self::ProductionOrdersOperate,
            self::ProductionOrdersSubmitForReview,
            self::ProductionOrdersRejectReview,
            self::ProductionOrdersComplete,
            self::ProductionOrdersCancel,
            self::ProductionOrdersExport,
            self::ProductionOrdersPrintLabels,
            self::ProductionRemnantsView,
            self::ProductionRemnantsAdjust,
            self::ShrinkWrapsView,
            self::ShrinkWrapsCreate,
            self::ShrinkWrapTypesManage,
            self::InventoryMovementsView,
            self::InventoryMovementsCreate,
            self::FinishedInventoryView,
            self::FinishedInventoryMovementsView,
            self::FinishedInventoryMovementsCreate,
            self::QuotationsViewOwn,
            self::QuotationsViewAll,
            self::QuotationsCreate,
            self::QuotationsEdit,
            self::QuotationsUpdateStatus,
            self::QuotationsConvertToOrder,
            self::QuotationsExportPdf,
            self::SalesOrdersViewOwn,
            self::SalesOrdersViewAll,
            self::SalesOrdersCreate,
            self::SalesOrdersEdit,
            self::SalesOrdersEditOwn,
            self::SalesOrdersUpdateStatus,
            self::SalesOrdersApprove,
            self::ClientsView,
            self::ClientsCreate,
            self::ClientsEdit,
            self::ClientsDeactivate,
            self::ClientsDelete,
            self::PriceListsView,
            self::PaintDevelopmentRequestsViewOwn,
            self::PaintDevelopmentRequestsViewAll,
            self::PaintDevelopmentRequestsCreate,
            self::PaintDevelopmentRequestsEdit,
            self::PaintDevelopmentRequestsSubmit,
            self::PaintDevelopmentRequestsUpdateStatus,
            self::PaintDevelopmentRequestsExportPdf,
            self::AlertsView,
            self::AlertsResolve,
            self::QrCodesView,
            self::QrCodesUpdate,
            self::QrCodesManageDocuments,
            self::WarehousesView,
            self::WarehousesViewAll,
            self::WarehousesCreate,
            self::WarehousesEdit,
            self::WarehousesAssignUsers,
            self::WarehousesDelete => false,
        };
    }

    /**
     * Dependencias directas: un rol no puede tener este permiso sin ellas, porque dejaría pantallas o acciones que
     * responden 403 o, en el caso de los costos, formularios que no se pueden completar.
     *
     * @return array<int, Permission>
     */
    public function requires(): array
    {
        return match ($this) {
            self::UsersCreate,
            self::UsersEdit,
            self::UsersDelete,
            self::UsersManageRoles => [self::UsersView],
            self::RolesCreate,
            self::RolesEdit,
            self::RolesDelete => [self::RolesView],
            // Las entradas de auditoría incluyen precios y costos (B20).
            self::AuditLogsView => [self::CostsView],
            self::CatalogsCreate,
            self::CatalogsEdit,
            self::CatalogsDelete => [self::CatalogsView],
            // Los tipos viven en Configuración → Catálogos, cuya pestaña se ve con catalogs.view.
            self::ShrinkWrapTypesManage => [self::CatalogsView],
            // Viven en Configuración → Catálogos, cuya pestaña se ve con catalogs.view.
            self::SuppliersManage => [self::CatalogsView],
            self::ShrinkWrapsCreate => [self::ShrinkWrapsView],
            // Los diálogos viven en el listado de saldos y en su detalle.
            self::ProductionRemnantsAdjust => [self::ProductionRemnantsView],
            self::ProductsCreate,
            self::ProductsEdit,
            self::ProductsDelete,
            self::ProductsManageVariants,
            self::ProductsManageDocuments,
            self::ProductsDownloadDocuments => [self::ProductsView],
            // La casilla "Producto activo" vive en el formulario de edición.
            self::ProductsDeactivate => [self::ProductsEdit],
            // El margen de venta se edita en la lista de precios: sin verla, el permiso no serviría para eso.
            self::CostsUpdate => [self::CostsView, self::PriceListsView],
            self::FormulasCreate,
            self::FormulasEdit,
            self::FormulasActivate,
            self::FormulasDelete => [self::FormulasView],
            self::RawMaterialsCreate,
            self::RawMaterialsEdit,
            self::RawMaterialsDeactivate,
            self::RawMaterialsReactivate,
            self::RawMaterialsDelete => [self::RawMaterialsView],
            self::ProductionOrdersCreate,
            self::ProductionOrdersOperate,
            self::ProductionOrdersSubmitForReview,
            self::ProductionOrdersRejectReview,
            self::ProductionOrdersComplete,
            self::ProductionOrdersCancel,
            self::ProductionOrdersExport,
            self::ProductionOrdersPrintLabels => [self::ProductionOrdersView],
            // Registrar una entrada exige escribir el precio del lote (B19).
            self::InventoryMovementsCreate => [self::InventoryMovementsView, self::CostsView],
            self::FinishedInventoryMovementsView => [self::FinishedInventoryView],
            self::FinishedInventoryMovementsCreate => [self::FinishedInventoryMovementsView],
            self::QuotationsViewAll,
            self::QuotationsCreate,
            self::QuotationsEdit,
            self::QuotationsUpdateStatus,
            self::QuotationsExportPdf => [self::QuotationsViewOwn],
            // QuotationPolicy::convertToOrder exige además crear pedidos.
            self::QuotationsConvertToOrder => [self::QuotationsViewOwn, self::SalesOrdersCreate],
            self::SalesOrdersViewAll,
            self::SalesOrdersCreate,
            self::SalesOrdersEdit,
            self::SalesOrdersEditOwn,
            self::SalesOrdersUpdateStatus => [self::SalesOrdersViewOwn],
            // Decidir sobre pedidos ajenos exige ver todos: sin view_all, el enlace del aviso daría 403.
            self::SalesOrdersApprove,
            self::SalesOrdersReceiveApprovalRequests => [self::SalesOrdersViewAll],
            // El aviso vive en Alertas y quien lo recibe lo marca como registrado; el de un movimiento manual enlaza a la
            // ficha de la materia prima (el de una OP, a la OP, si se puede ver).
            self::RawMaterialsReceiveSicoqAlerts => [self::AlertsResolve, self::RawMaterialsView],
            self::ClientsCreate,
            self::ClientsEdit,
            self::ClientsDelete => [self::ClientsView],
            self::ClientsDeactivate => [self::ClientsEdit],
            self::PaintDevelopmentRequestsViewAll,
            self::PaintDevelopmentRequestsCreate,
            self::PaintDevelopmentRequestsEdit,
            self::PaintDevelopmentRequestsSubmit,
            self::PaintDevelopmentRequestsUpdateStatus,
            self::PaintDevelopmentRequestsExportPdf => [self::PaintDevelopmentRequestsViewOwn],
            self::AlertsResolve => [self::AlertsView],
            self::QrCodesUpdate,
            self::QrCodesManageDocuments => [self::QrCodesView],
            self::WarehousesViewAll,
            self::WarehousesCreate,
            self::WarehousesEdit,
            self::WarehousesAssignUsers,
            self::WarehousesDelete => [self::WarehousesView],
            default => [],
        };
    }

    /**
     * Dependencias directas e indirectas (p. ej. `products.deactivate` → `products.edit` → `products.view`).
     *
     * @return array<int, Permission>
     */
    public function dependencies(): array
    {
        $resolved = [];
        $pending = $this->requires();

        while ($pending !== []) {
            $permission = array_shift($pending);

            if (in_array($permission, $resolved, true)) {
                continue;
            }

            $resolved[] = $permission;
            array_push($pending, ...$permission->requires());
        }

        return $resolved;
    }

    /**
     * Roles del sistema que reciben este permiso por defecto.
     *
     * SuperAdmin no aparece: recibe todos los permisos por definición (ver SystemRole).
     *
     * @return array<int, SystemRole>
     */
    public function defaultRoles(): array
    {
        return match ($this) {
            self::DashboardView,
            self::FinishedInventoryView => [
                SystemRole::Admin,
                SystemRole::Production,
                SystemRole::Operator,
                SystemRole::Commercial,
                SystemRole::CommercialCoordination,
            ],
            self::UsersView,
            self::UsersCreate,
            self::UsersEdit,
            self::UsersManageRoles,
            self::CatalogsView,
            self::ProductsCreate,
            self::ProductsEdit,
            self::ProductsDeactivate,
            self::CostsView,
            self::CostsUpdate,
            self::FormulasView,
            self::FormulasCreate,
            self::FormulasEdit,
            self::FormulasActivate,
            self::RawMaterialsCreate,
            self::RawMaterialsEdit,
            self::RawMaterialsDeactivate,
            self::RawMaterialsReactivate,
            self::ProductionOrdersCancel,
            self::InventoryMovementsCreate,
            self::ClientsDelete,
            self::PaintDevelopmentRequestsViewAll,
            self::PaintDevelopmentRequestsUpdateStatus,
            self::QrCodesUpdate,
            self::WarehousesViewAll,
            self::WarehousesCreate,
            self::WarehousesEdit,
            self::WarehousesAssignUsers,
            self::ShrinkWrapTypesManage,
            self::SuppliersManage => [
                SystemRole::Admin,
            ],
            self::UsersDelete,
            self::RolesView,
            self::RolesCreate,
            self::RolesEdit,
            self::RolesDelete,
            self::AuditLogsView,
            self::CatalogsCreate,
            self::CatalogsEdit,
            self::CatalogsDelete,
            self::ProductsDelete,
            self::FormulasDelete,
            self::RawMaterialsDelete,
            self::WarehousesDelete => [],
            self::ProductsView,
            self::ProductsDownloadDocuments,
            self::SalesOrdersViewOwn,
            self::QrCodesView,
            self::WarehousesView => [
                SystemRole::Admin,
                SystemRole::Production,
                SystemRole::Commercial,
                SystemRole::CommercialCoordination,
            ],
            self::ProductsManageVariants,
            self::RawMaterialsView,
            self::ProductionOrdersCreate,
            self::ProductionOrdersRejectReview,
            self::ProductionOrdersComplete,
            // Estampitas de lote: las imprime Producción (decisión del 2026-10-02).
            self::ProductionOrdersPrintLabels,
            // Corregir el certificado de un lote lo resuelve la planta, sin depender del administrador.
            self::QrCodesManageDocuments,
            // Producción registra en SICOQ los movimientos de las sustancias controladas y marca el aviso como hecho
            // (decisión del 2026-12-01); con eso resuelve también las demás alertas que ve (stock y vencimiento).
            self::AlertsResolve,
            self::RawMaterialsReceiveSicoqAlerts => [
                SystemRole::Admin,
                SystemRole::Production,
            ],
            // La coordinación comercial también despacha, sigue todos los pedidos y ve las alertas.
            self::FinishedInventoryMovementsView,
            self::FinishedInventoryMovementsCreate,
            self::SalesOrdersViewAll,
            self::SalesOrdersUpdateStatus,
            self::AlertsView => [
                SystemRole::Admin,
                SystemRole::Production,
                SystemRole::CommercialCoordination,
            ],
            // Lo comercial que no hace Comercial: todas las cotizaciones, editar pedidos y clientes, documentos de
            // producto y aprobar pedidos.
            self::QuotationsViewAll,
            self::SalesOrdersEdit,
            self::SalesOrdersApprove,
            self::ClientsEdit,
            self::ClientsDeactivate,
            self::ProductsManageDocuments => [
                SystemRole::Admin,
                SystemRole::CommercialCoordination,
            ],
            // Solo elige a quién le llega el aviso «por aprobar»: no lo tiene Admin (ver isRecipientOnly()).
            self::SalesOrdersReceiveApprovalRequests => [
                SystemRole::CommercialCoordination,
            ],
            self::ProductionOrdersView,
            self::ProductionOrdersOperate,
            self::ProductionOrdersSubmitForReview,
            self::ProductionOrdersExport,
            self::ProductionRemnantsView,
            // Dar de baja y corregir saldos: los maneja el operario, que sabe cuál se secó o cuánto pesa (decisión del
            // 2026-11-18). Siempre con nota y en el historial con su nombre.
            self::ProductionRemnantsAdjust,
            self::InventoryMovementsView,
            // Termoencogido (3.8): lo registra quien lo hace en planta.
            self::ShrinkWrapsView,
            self::ShrinkWrapsCreate => [
                SystemRole::Admin,
                SystemRole::Production,
                SystemRole::Operator,
            ],
            self::QuotationsViewOwn,
            self::QuotationsCreate,
            self::QuotationsEdit,
            self::QuotationsUpdateStatus,
            self::QuotationsConvertToOrder,
            self::QuotationsExportPdf,
            self::SalesOrdersCreate,
            self::ClientsView,
            self::ClientsCreate,
            self::PriceListsView,
            self::PaintDevelopmentRequestsViewOwn,
            self::PaintDevelopmentRequestsCreate,
            self::PaintDevelopmentRequestsEdit,
            self::PaintDevelopmentRequestsSubmit,
            self::PaintDevelopmentRequestsExportPdf => [
                SystemRole::Admin,
                SystemRole::Commercial,
                SystemRole::CommercialCoordination,
            ],
            // Admin y coordinación ya editan todos con `sales_orders.edit`; lo tienen para seguir teniendo todo lo de Comercial.
            self::SalesOrdersEditOwn => [
                SystemRole::Admin,
                SystemRole::Commercial,
                SystemRole::CommercialCoordination,
            ],
        };
    }
}
