<?php
/**
 * GAC - Vista de Lista de Asuntos de Email
 */

$content = ob_start();
?>

<div class="admin-container">
    <div class="admin-header">
        <h1 class="admin-title">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display: inline-block; vertical-align: middle; margin-right: 8px;">
                <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
                <polyline points="22,6 12,13 2,6"></polyline>
            </svg>
            Asuntos de correo
        </h1>
    </div>

    <div class="admin-content">
        <?php $category_filter = $category_filter ?? 'general'; ?>
        <?php
        $is_special_tab = in_array($category_filter, ['especial_leer', 'especial_no_leer'], true);
        $main_tab = $is_special_tab ? 'especiales' : $category_filter;
        ?>
        <div class="subject-category-bar">
            <div class="subject-category-switch subject-category-switch--4" data-active="<?= htmlspecialchars($main_tab) ?>" id="subjectCategorySwitch">
                <div class="subject-category-track" id="subjectCategoryTabs" role="tablist" aria-label="Categoría de asuntos">
                    <span class="subject-category-slider" aria-hidden="true"></span>
                    <button type="button"
                       class="subject-category-option <?= $main_tab === 'general' ? 'is-active' : '' ?>"
                       data-category="general"
                       role="tab"
                       aria-selected="<?= $main_tab === 'general' ? 'true' : 'false' ?>">Generales</button>
                    <button type="button"
                       class="subject-category-option <?= $main_tab === 'modo_hogar' ? 'is-active' : '' ?>"
                       data-category="modo_hogar"
                       role="tab"
                       aria-selected="<?= $main_tab === 'modo_hogar' ? 'true' : 'false' ?>">Código Temporal</button>
                    <button type="button"
                       class="subject-category-option <?= $main_tab === 'modo_viaje' ? 'is-active' : '' ?>"
                       data-category="modo_viaje"
                       role="tab"
                       aria-selected="<?= $main_tab === 'modo_viaje' ? 'true' : 'false' ?>">Actualizar Hogar</button>
                    <button type="button"
                       class="subject-category-option <?= $main_tab === 'especiales' ? 'is-active' : '' ?>"
                       data-category="especial_leer"
                       data-main="especiales"
                       role="tab"
                       aria-selected="<?= $main_tab === 'especiales' ? 'true' : 'false' ?>">Asuntos especiales</button>
                </div>
            </div>
        </div>

        <div class="subject-special-subbar<?= $is_special_tab ? '' : ' is-hidden' ?>" id="subjectSpecialSubbar" aria-hidden="<?= $is_special_tab ? 'false' : 'true' ?>">
            <div class="subject-special-switch" id="subjectSpecialSwitch" data-active="<?= htmlspecialchars($is_special_tab ? $category_filter : 'especial_leer') ?>">
                <button type="button"
                   class="subject-special-option <?= (!$is_special_tab || $category_filter === 'especial_leer') ? 'is-active' : '' ?>"
                   data-category="especial_leer">Sí se leen</button>
                <button type="button"
                   class="subject-special-option <?= $category_filter === 'especial_no_leer' ? 'is-active' : '' ?>"
                   data-category="especial_no_leer">No se leen</button>
            </div>
            <p class="subject-special-hint" id="subjectSpecialHint">
                <?= $category_filter === 'especial_no_leer'
                    ? 'Se reconocen y se marcan procesados, pero no se guardan (ej. compras).'
                    : '' ?>
            </p>
        </div>

        <div class="table-controls">
            <div class="table-controls-left">
                <div class="search-input-wrapper">
                    <span class="search-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="11" cy="11" r="8"></circle>
                            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                        </svg>
                    </span>
                    <input 
                        type="text" 
                        id="searchInput" 
                        class="search-input" 
                        placeholder="Buscar por plataforma o asunto..." 
                        value="<?= htmlspecialchars($search_query ?? '') ?>"
                        autocomplete="off"
                    >
                    <button type="button" id="clearSearch" class="clear-search-btn" style="display: <?= !empty($search_query) ? 'flex' : 'none' ?>;">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <line x1="18" y1="6" x2="6" y2="18"></line>
                            <line x1="6" y1="6" x2="18" y2="18"></line>
                        </svg>
                    </button>
                </div>
            </div>
            
            <div class="table-controls-right">
                <?php if (function_exists('user_can_action') && user_can_action('registro_asuntos', 'agregar')): ?>
                <button type="button" id="btnNewSubject" class="btn btn-primary btn-new-subject">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <line x1="12" y1="5" x2="12" y2="19"></line>
                        <line x1="5" y1="12" x2="19" y2="12"></line>
                    </svg>
                    Nuevo asunto
                </button>
                <?php endif; ?>
                <div class="per-page-selector">
                    <label for="perPageSelect" class="per-page-label">Mostrar:</label>
                    <select id="perPageSelect" class="form-select">
                        <?php 
                        $validPerPage = $valid_per_page ?? [10, 15, 30, 60, 100, 0];
                        $currentPerPage = $per_page ?? 15;
                        foreach ($validPerPage as $option): 
                            $optionValue = $option === 0 ? 'all' : $option;
                            $optionLabel = $option === 0 ? 'Todos' : $option;
                            $isSelected = ($currentPerPage == $option || ($option === 0 && ($currentPerPage === 'all' || $currentPerPage === 0)));
                        ?>
                            <option value="<?= $optionValue ?>" <?= $isSelected ? 'selected' : '' ?>>
                                <?= $optionLabel ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>

        <!-- Tabla de asuntos -->
        <div id="subjectsTableHost" class="subjects-table-host">
            <?php require base_path('views/admin/email_subjects/_table.php'); ?>
        </div>

        <div class="special-access-panel is-hidden" id="specialAccessPanel" aria-hidden="true">
            <div class="special-access-header">
                <div>
                    <h3 class="special-access-title">Usuarios que pueden ver el contenido del asunto seleccionado</h3>
                    <p class="special-access-desc" id="specialAccessSelectedLabel">Selecciona un asunto con el ícono de usuarios.</p>
                </div>
                <button type="button" class="btn btn-secondary btn-sm" id="specialAccessClose">Cerrar</button>
            </div>
            <div class="special-access-toolbar">
                <div class="special-access-search-wrap">
                    <input type="text" id="specialAccessSearch" class="form-input" placeholder="Filtrar por usuario..." autocomplete="off">
                </div>
                <div class="special-access-bulk">
                    <button type="button" class="btn btn-secondary btn-sm" id="specialAccessMarkAll">Marcar todo</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="specialAccessUnmarkAll">Desmarcar todo</button>
                </div>
            </div>
            <div id="specialAccessList" class="special-access-list">
                <p class="empty-message">Selecciona un asunto…</p>
            </div>
        </div>
    </div>
</div>

<!-- Modal para nuevo/editar asunto -->
<div id="subjectModal" class="modal hidden">
    <div class="modal-overlay"></div>
    <div class="modal-container">
        <div class="modal-header">
            <h2 class="modal-title" id="modalTitle">Nuevo Asunto</h2>
            <button type="button" class="modal-close" id="closeSubjectModal">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <line x1="18" y1="6" x2="6" y2="18"></line>
                    <line x1="6" y1="6" x2="18" y2="18"></line>
                </svg>
            </button>
        </div>
        <div class="modal-content">
            <form id="emailSubjectForm" class="admin-form email-subjects-form" novalidate>
                <input type="hidden" id="subjectId" name="id" value="">
                <input type="hidden" id="modal_category" name="category" value="<?= htmlspecialchars($category_filter ?? 'general') ?>">
                
                <div class="form-group">
                    <label for="modal_platform_id" class="form-label">
                        <svg class="form-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect>
                            <line x1="8" y1="21" x2="16" y2="21"></line>
                            <line x1="12" y1="17" x2="12" y2="21"></line>
                        </svg>
                        Plataforma <span class="required">*</span>
                    </label>
                    <select 
                        id="modal_platform_id" 
                        name="platform_id" 
                        class="form-select" 
                        required
                    >
                        <option value="" disabled selected>Seleccione una plataforma</option>
                        <?php 
                        // Cargar plataformas para el modal
                        use Gac\Repositories\PlatformRepository;
                        $platformRepo = new PlatformRepository();
                        $platforms = $platformRepo->findAllEnabled();
                        foreach ($platforms as $platform): 
                        ?>
                            <option value="<?= $platform['id'] ?>">
                                <?= htmlspecialchars($platform['display_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <span class="form-error" id="modalPlatformError"></span>
                </div>

                <div class="form-group">
                    <label for="modal_subject_line" class="form-label">
                        <svg class="form-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
                            <polyline points="22,6 12,13 2,6"></polyline>
                        </svg>
                        Asunto <span class="required">*</span>
                    </label>
                    <input 
                        type="text" 
                        id="modal_subject_line" 
                        name="subject_line" 
                        class="form-input" 
                        placeholder="Ej: Tu enlace para restablecer tu contraseña requerido a las"
                        value=""
                        required
                        maxlength="500"
                    >
                    <span class="form-error" id="modalSubjectLineError"></span>
                    <small class="form-help">Coincide exacto o si el correo <strong>empieza</strong> con este texto (útil cuando Netflix agrega la hora al final). No hace falta registrar la hora. También reconoce Fwd:/Re:.</small>
                </div>

                <div class="form-group" id="modalBodyMatchGroup" style="display: none;">
                    <label for="modal_body_match" class="form-label">
                        Contenido del cuerpo <span class="required">*</span>
                    </label>
                    <textarea
                        id="modal_body_match"
                        name="body_match"
                        class="form-input"
                        rows="5"
                        placeholder="Pega un fragmento característico del cuerpo (ej. “finalizar una compra” o “cambiar la información de tu cuenta”)"
                    ></textarea>
                    <span class="form-error" id="modalBodyMatchError"></span>
                    <small class="form-help">El cron compara este texto (normalizado) dentro del cuerpo del correo para distinguir emails con el mismo asunto.</small>
                </div>

                <div class="form-actions">
                    <button type="button" class="btn btn-secondary" id="cancelSubjectBtn">Cancelar</button>
                    <button type="submit" class="btn btn-primary">
                        <span class="btn-text">Guardar Asunto</span>
                        <span class="btn-loader" style="display: none;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 12a9 9 0 11-6.219-8.56"/>
                            </svg>
                        </span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();

$title = $title ?? 'Asuntos de correo';
$show_nav = true;
$show_footer = true;
$footer_text = '';
$footer_whatsapp = false;
$additional_css = ['/assets/css/admin/main.css', '/assets/css/admin/email_subjects.css'];
$additional_js = ['/assets/js/admin/search-ajax.js', '/assets/js/admin/email_subjects.js'];

require base_path('views/layouts/main.php');
?>
