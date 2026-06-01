<?php
if (!function_exists('admin_auth_bootstrap_session')) {
    require_once __DIR__ . '/../includes/auth.php';
}

admin_auth_bootstrap_session();

$employee_name = 'Khách';
$employee_email = 'hello@example.com';

$currentAdmin = admin_auth_current_user();
if ($currentAdmin) {
    $employee_name = $currentAdmin['hoten'] ?? $employee_name;
    $employee_email = $currentAdmin['email'] ?? $employee_email;
}

$danhmucOptions = [];
$tonKhoOptions = [];

try {
    $menuDb = isset($GLOBALS['admin_db']) && $GLOBALS['admin_db'] instanceof connect_db
        ? $GLOBALS['admin_db']
        : new connect_db();

    $conn = $menuDb->getConnection();
    $GLOBALS['conn'] = $conn;

    $danhmucOptions = $menuDb->xuatdulieu("SELECT iddm, tendanhmuc FROM danhmuc");
    $tonKhoOptions = $menuDb->xuatdulieu("SELECT idloaiTK, tenloaiTK FROM loaitonkho");
} catch (Throwable $th) {
    error_log('admin header menu load error: ' . $th->getMessage());
}


?>
<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">

    <meta http-equiv="X-UA-Compatible" content="IE=edge" />

    <meta content="width=device-width, initial-scale=1.0, shrink-to-fit=no" name="viewport" />
    <link rel="icon" href="assets/img/kaiadmin/favicon.ico" type="image/x-icon" />

    <!-- Fonts và icons -->
    <script src="assets/js/plugin/webfont/webfont.min.js"></script>
    <!-- Bootstrap 5 (CSS) -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <!-- Bootstrap 5 (JS + Popper) -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        WebFont.load({
            google: { families: ["Public Sans:300,400,500,600,700"] },
            custom: {
                families: [
                    "Font Awesome 5 Solid",
                    "Font Awesome 5 Regular",
                    "Font Awesome 5 Brands",
                    "simple-line-icons",
                ],
                urls: ["assets/css/fonts.min.css"],
            },
            active: function () {
                sessionStorage.fonts = true;
            },
        });
    </script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <!-- CSS Files -->
    <link rel="stylesheet" href="assets/css/bootstrap.min.css" />
    <link rel="stylesheet" href="assets/css/plugins.min.css" />
    <link rel="stylesheet" href="assets/css/kaiadmin.min.css" />

    <!-- CSS chỉ để demo, không bao gồm trong dự án của bạn -->
    <link rel="stylesheet" href="assets/css/demo.css" />
    <!-- SweetAlert2 for modal-style flash messages -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>

<body>
<?php if (!empty($_SESSION['admin_flash']) && is_array($_SESSION['admin_flash'])):
    $af = $_SESSION['admin_flash'];
    $af_type = $af['type'] ?? 'info';
    $af_message = $af['message'] ?? '';
    unset($_SESSION['admin_flash']);
    $swal_icon = ($af_type === 'success') ? 'success' : (($af_type === 'danger') ? 'error' : (($af_type === 'warning') ? 'warning' : 'info'));
?>
<script>
document.addEventListener('DOMContentLoaded', function(){
    var message = <?php echo json_encode($af_message); ?>;
    var icon = <?php echo json_encode($swal_icon); ?>;
    if (typeof Swal !== 'undefined') {
        Swal.fire({
            icon: icon,
            html: message,
            confirmButtonText: 'OK'
        });
    } else {
        // fallback to bootstrap alert if SweetAlert is not available
        var container = document.createElement('div');
        container.className = 'container-fluid mt-3';
        container.innerHTML = '<div class="alert alert-' + <?php echo json_encode(htmlspecialchars($af_type)); ?> + ' alert-dismissible fade show" role="alert">' +
            message + '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
        document.body.insertBefore(container, document.body.firstChild);
    }
});
</script>
<?php endif; ?>

    <div class="main-panel">
        <!-- Sidebar -->
        <div class="sidebar" data-background-color="dark">
            <div class="sidebar-logo">
                <!-- Logo Header -->
                <div class="logo-header" data-background-color="dark">
                    <a href="index.php">
                        <h1 class="m-0" style="color: #fcac3c"><i class="fa fa-utensils me-3"
                                style="color: #fcac3c"></i>Restoran
                        </h1>
                    </a>
                    <div class="nav-toggle">
                        <button class="btn btn-toggle toggle-sidebar">
                            <i class="gg-menu-right"></i>
                        </button>
                        <button class="btn btn-toggle sidenav-toggler">
                            <i class="gg-menu-left"></i>
                        </button>
                    </div>
                    <button class="topbar-toggler more">
                        <i class="gg-more-vertical-alt"></i>
                    </button>
                </div>
                <!-- End Logo Header -->
            </div>
            <div class="sidebar-wrapper scrollbar scrollbar-inner">
                <div class="sidebar-content">
                    <ul class="nav nav-secondary">
                        <?php
               
                        $current_page = isset($_GET['page']) ? $_GET['page'] : '';
                        ?>
                        <?php if (admin_auth_has_permission('Xem trang chu')): ?>
                            <li class="nav-item actives <?php echo ($current_page == 'erp.php') ? 'active' : ''; ?>">
                                <a href="index.php?page=erp.php">
                                    <i class="fas fa-home"></i>
                                    <p>Trang chủ</p>
                                </a>
                            </li>
                        <?php endif; ?>
                        <li class="nav-item <?php echo ($current_page == 'xemthongtin') ? 'active' : ''; ?>">
                            <a href="index.php?page=xemthongtin">
                                <i class="fas fa-user-cog"></i>
                                <p>Quản lý tài khoản</p>
                            </a>
                        </li>
                        <li class="nav-item <?php echo ($current_page == 'change_password') ? 'active' : ''; ?>">
                            <a href="index.php?page=change_password">
                                <i class="fas fa-key"></i>
                                <p>Đổi mật khẩu</p>
                            </a>
                        </li>
                        <?php if (admin_auth_is_logged_in()): ?>
                            <li class="nav-item">
                                <a href="index.php?page=dangxuat">
                                    <i class="fas fa-sign-out-alt"></i>
                                    <p>Đăng xuất</p>
                                </a>
                            </li>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>
        </div>
        <!-- End Sidebar -->
        <div class="main-header">
            <div class="main-header-logo">
                <!-- Logo Header -->
                <div class="logo-header" data-background-color="dark">
                    <a href="index.html" class="logo">
                        <img src="assets/img/kaiadmin/logo_light.svg" alt="navbar brand" class="navbar-brand"
                            height="20" />
                    </a>
                    <div class="nav-toggle">
                        <button class="btn btn-toggle toggle-sidebar">
                            <i class="gg-menu-right"></i>
                        </button>
                        <button class="btn btn-toggle sidenav-toggler">
                            <i class="gg-menu-left"></i>
                        </button>
                    </div>
                    <button class="topbar-toggler more">
                        <i class="gg-more-vertical-alt"></i>
                    </button>
                </div>
                <!-- End Logo Header -->
            </div>
            <!-- Navbar Header -->
            <nav class="navbar navbar-header navbar-header-transparent navbar-expand-lg border-bottom">
                <div class="container-fluid">
                 

                    <ul class="navbar-nav topbar-nav ms-md-auto align-items-center">
                       
                       

                        <li class="nav-item topbar-user dropdown hidden-caret">
                            <a class="dropdown-toggle profile-pic" data-bs-toggle="dropdown" href="#"
                                aria-expanded="false">
                                <div class="avatar-sm">
                                    <img src="assets/img/profile.jpg" alt="Hình ảnh hồ sơ"
                                        class="avatar-img rounded-circle" />
                                </div>
                                <span class="profile-username">
                                    <span class="op-7">Xin chào,</span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($employee_name); ?></span>
                                </span>
                            </a>
                            <ul class="dropdown-menu dropdown-user animated fadeIn">
                                <div class="dropdown-user-scroll scrollbar-outer">
                                    <li>
                                        <div class="user-box">
                                            <div class="avatar-lg">
                                                <img src="assets/img/profile.jpg" alt="Hình ảnh hồ sơ"
                                                    class="avatar-img rounded" />
                                            </div>
                                            <div class="u-text">
                                                <h4><?php echo htmlspecialchars($employee_name); ?></h4>
                                                <p class="text-muted"><?php echo htmlspecialchars($employee_email); ?>
                                                </p>
                                                <a href="index.php?page=xemthongtin" class="btn btn-xs btn-secondary btn-sm">Xem hồ
                                                    sơ</a>
                                            </div>
                                        </div>
                                    </li>
                                    <li>
                                        <div class="dropdown-divider"></div>
                                     
                                        <a class="dropdown-item" href="index.php?page=change_password">Đổi mật khẩu</a>
                                   
                                        <div class="dropdown-divider"></div>
                
                                        <div class="dropdown-divider"></div>
                                        <?php if (admin_auth_is_logged_in()): ?>
                                            <a class="dropdown-item" href="index.php?page=dangxuat">Đăng xuất</a>
                                        <?php endif; ?>
                                    </li>
                                </div>
                            </ul>
                        </li>
                    </ul>
                </div>
            </nav>
            <!-- End Navbar -->
        </div>






