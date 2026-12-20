<?php
$current_page = basename($_SERVER['PHP_SELF']);

$user_level_session = $_SESSION['user_level'] ?? null;
$is_admin = $user->isAdmin();
$is_nivel0 = $user->isNivel0();
$is_nivel1 = $user->isNivel1();
$is_nivel2 = $user->isNivel2();

$can_view_eventos = $is_admin || $is_nivel0 || $is_nivel1 || $is_nivel2;
$is_professor = $user->isProfessor();
$pode_ver_alertas = $is_admin || $is_nivel0 || $is_nivel1 || $user->isCoordenador() || $is_professor;
$pode_ver_termos = $is_admin || $is_nivel0 || $is_nivel1 || $is_nivel2;
$can_view_alunos = $is_admin || $is_nivel0 || $is_nivel1 || $is_nivel2
    || $user_level_session === 'nivel0' || $user_level_session === 'nivel1'
    || $user_level_session === 'nivel2' || $user_level_session === 'administrador';
?>

<ul class="nav flex-column">
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'index.php' ? 'active' : ''; ?>" href="index.php">
            <i class="bi bi-house-door"></i> Dashboard
        </a>
    </li>

    <?php if ($can_view_eventos): ?>
    <li class="nav-item mt-2">
        <small class="sidebar-section-label">Operação</small>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'eventos.php' ? 'active' : ''; ?>" href="eventos.php">
            <i class="bi bi-calendar-event"></i> Eventos
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'eventos_por_tipo.php' ? 'active' : ''; ?>" href="eventos_por_tipo.php">
            <i class="bi bi-grid-3x3-gap"></i> Eventos por tipo
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'evento_grupo.php' ? 'active' : ''; ?>" href="evento_grupo.php">
            <i class="bi bi-people"></i> Evento de grupo
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'horarios_turmas.php' ? 'active' : ''; ?>" href="horarios_turmas.php">
            <i class="bi bi-calendar-week"></i> Horários
        </a>
    </li>
    <?php if ($pode_ver_alertas && (!$is_nivel2 || $is_professor || $user->isCoordenador())): ?>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'alertas.php' ? 'active' : ''; ?>" href="alertas.php">
            <i class="bi bi-exclamation-triangle"></i> Alertas
        </a>
    </li>
    <?php endif; ?>
    <?php
    $paginas_autorizacoes = ['autorizacoes.php', 'autorizacao_registrar.php', 'termos_autorizacao.php', 'termo_autorizacao_ver.php', 'termo_autorizacao_editar.php'];
    $menu_autorizacoes_aberto = in_array($current_page, $paginas_autorizacoes, true);
    if (!isset($menu_autorizacoes_uid)) {
        $menu_autorizacoes_uid = 0;
    }
    $menu_autorizacoes_uid++;
    $menu_autorizacoes_id = 'menuAutorizacoes' . $menu_autorizacoes_uid;
    ?>
    <li class="nav-item">
        <a class="nav-link d-flex justify-content-between align-items-center <?php echo $menu_autorizacoes_aberto ? 'active' : ''; ?>"
           data-bs-toggle="collapse" href="#<?php echo $menu_autorizacoes_id; ?>" role="button"
           aria-expanded="<?php echo $menu_autorizacoes_aberto ? 'true' : 'false'; ?>"
           aria-controls="<?php echo $menu_autorizacoes_id; ?>">
            <span><i class="bi bi-clipboard-check"></i> Autorizações</span>
            <i class="bi bi-chevron-down small"></i>
        </a>
        <div class="collapse <?php echo $menu_autorizacoes_aberto ? 'show' : ''; ?>" id="<?php echo $menu_autorizacoes_id; ?>">
            <ul class="nav flex-column sidebar-submenu">
                <li class="nav-item">
                    <a class="nav-link <?php echo in_array($current_page, ['autorizacoes.php', 'autorizacao_registrar.php'], true) ? 'active' : ''; ?>" href="autorizacoes.php">
                        <i class="bi bi-door-open"></i> Entrada e saída
                    </a>
                </li>
                <?php if ($pode_ver_termos): ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo in_array($current_page, ['termos_autorizacao.php', 'termo_autorizacao_ver.php', 'termo_autorizacao_editar.php'], true) ? 'active' : ''; ?>" href="termos_autorizacao.php">
                        <i class="bi bi-people"></i> Participação em atividades
                    </a>
                </li>
                <?php endif; ?>
            </ul>
        </div>
    </li>
    <?php if ($is_admin): ?>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'emails_enviados.php' ? 'active' : ''; ?>" href="emails_enviados.php">
            <i class="bi bi-envelope-check"></i> E-mails enviados
        </a>
    </li>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($can_view_alunos): ?>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'alunos.php' && empty($_GET['desistentes']) ? 'active' : ''; ?>" href="alunos.php">
            <i class="bi bi-person"></i> Alunos
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'boletim.php' ? 'active' : ''; ?>" href="boletim.php">
            <i class="bi bi-journal-text"></i> Boletim
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'alunos_maiores.php' ? 'active' : ''; ?>" href="alunos_maiores.php">
            <i class="bi bi-person-check"></i> Alunos maiores de idade
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'alunos.php' && !empty($_GET['desistentes']) ? 'active' : ''; ?>" href="alunos.php?desistentes=1">
            <i class="bi bi-person-x"></i> Alunos desistentes
        </a>
    </li>
    <?php endif; ?>

    <?php if ($is_admin): ?>
    <li class="nav-item mt-3">
        <small class="sidebar-section-label">Configuração</small>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'cursos.php' ? 'active' : ''; ?>" href="cursos.php">
            <i class="bi bi-book"></i> Cursos
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'turmas.php' ? 'active' : ''; ?>" href="turmas.php">
            <i class="bi bi-collection"></i> Turmas
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'turmas_sigaa.php' ? 'active' : ''; ?>" href="turmas_sigaa.php">
            <i class="bi bi-diagram-3"></i> Turmas SIGAA
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'tipos_eventos.php' ? 'active' : ''; ?>" href="tipos_eventos.php">
            <i class="bi bi-tags"></i> Tipos de Eventos
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'alertas_regras.php' ? 'active' : ''; ?>" href="alertas_regras.php">
            <i class="bi bi-bell"></i> Regras de Alerta
        </a>
    </li>
    <?php
    $paginas_config = ['configuracoes.php', 'api_sigaa_config.php', 'horarios_periodos.php', 'ldap_config.php', 'email_config.php', 'rede_ifrs_config.php'];
    $menu_config_aberto = in_array($current_page, $paginas_config, true);
    if (!isset($menu_config_uid)) {
        $menu_config_uid = 0;
    }
    $menu_config_uid++;
    $menu_config_id = 'menuConfig' . $menu_config_uid;
    ?>
    <li class="nav-item">
        <a class="nav-link d-flex justify-content-between align-items-center <?php echo $menu_config_aberto ? 'active' : ''; ?>"
           data-bs-toggle="collapse" href="#<?php echo $menu_config_id; ?>" role="button"
           aria-expanded="<?php echo $menu_config_aberto ? 'true' : 'false'; ?>"
           aria-controls="<?php echo $menu_config_id; ?>">
            <span><i class="bi bi-gear"></i> Configurações</span>
            <i class="bi bi-chevron-down small"></i>
        </a>
        <div class="collapse <?php echo $menu_config_aberto ? 'show' : ''; ?>" id="<?php echo $menu_config_id; ?>">
            <ul class="nav flex-column sidebar-submenu">
                <li class="nav-item">
                    <a class="nav-link <?php echo $current_page === 'configuracoes.php' ? 'active' : ''; ?>" href="configuracoes.php">
                        <i class="bi bi-sliders"></i> Geral
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo $current_page === 'api_sigaa_config.php' ? 'active' : ''; ?>" href="api_sigaa_config.php">
                        <i class="bi bi-cloud"></i> API SIGAA
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo $current_page === 'ldap_config.php' ? 'active' : ''; ?>" href="ldap_config.php">
                        <i class="bi bi-server"></i> LDAP
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo $current_page === 'email_config.php' ? 'active' : ''; ?>" href="email_config.php">
                        <i class="bi bi-envelope"></i> E-mail
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo $current_page === 'rede_ifrs_config.php' ? 'active' : ''; ?>" href="rede_ifrs_config.php">
                        <i class="bi bi-router"></i> Rede IFRS
                    </a>
                </li>
            </ul>
        </div>
    </li>
    <?php
    $paginas_usuarios = [
        'usuarios.php',
        'user_types.php',
        'admin_responsaveis.php',
        'alunos_sem_responsavel.php',
        'admin_responsavel_edit.php',
    ];
    $menu_usuarios_aberto = in_array($current_page, $paginas_usuarios, true);
    if (!isset($menu_usuarios_uid)) {
        $menu_usuarios_uid = 0;
    }
    $menu_usuarios_uid++;
    $menu_usuarios_id = 'menuUsuarios' . $menu_usuarios_uid;
    ?>
    <li class="nav-item">
        <a class="nav-link d-flex justify-content-between align-items-center <?php echo $menu_usuarios_aberto ? 'active' : ''; ?>"
           data-bs-toggle="collapse" href="#<?php echo $menu_usuarios_id; ?>" role="button"
           aria-expanded="<?php echo $menu_usuarios_aberto ? 'true' : 'false'; ?>"
           aria-controls="<?php echo $menu_usuarios_id; ?>">
            <span><i class="bi bi-people"></i> Usuários</span>
            <i class="bi bi-chevron-down small"></i>
        </a>
        <div class="collapse <?php echo $menu_usuarios_aberto ? 'show' : ''; ?>" id="<?php echo $menu_usuarios_id; ?>">
            <ul class="nav flex-column sidebar-submenu">
                <li class="nav-item">
                    <a class="nav-link <?php echo $current_page === 'usuarios.php' ? 'active' : ''; ?>" href="usuarios.php">
                        <i class="bi bi-building"></i> Servidores
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo in_array($current_page, ['admin_responsaveis.php', 'alunos_sem_responsavel.php', 'admin_responsavel_edit.php'], true) ? 'active' : ''; ?>" href="admin_responsaveis.php">
                        <i class="bi bi-person-heart"></i> Responsáveis
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo $current_page === 'user_types.php' ? 'active' : ''; ?>" href="user_types.php">
                        <i class="bi bi-person-badge"></i> Tipos de servidores
                    </a>
                </li>
            </ul>
        </div>
    </li>
    <?php endif; ?>

    <li class="nav-item mt-3">
        <small class="sidebar-section-label">Conta</small>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'meus_dados.php' ? 'active' : ''; ?>" href="meus_dados.php">
            <i class="bi bi-person"></i> Meus Dados
        </a>
    </li>
    <?php
    $user_data = $user->getById($_SESSION['user_id']);
    $can_change_password = $user_data && ($user_data['auth_type'] ?? 'local') === 'local';
    if ($can_change_password):
    ?>
    <li class="nav-item">
        <a class="nav-link <?php echo $current_page === 'alterar_senha.php' ? 'active' : ''; ?>" href="alterar_senha.php">
            <i class="bi bi-key"></i> Alterar Senha
        </a>
    </li>
    <?php endif; ?>
    <li class="nav-item">
        <a class="nav-link" href="logout.php">
            <i class="bi bi-box-arrow-right"></i> Sair
        </a>
    </li>
</ul>
