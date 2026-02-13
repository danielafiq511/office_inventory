<?php
session_start();
require_once 'config/database.php';

$error = '';
$formData = [
    'username' => '',
    'password' => ''
];

// Redirect if already logged in
if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    header('Location: dashboard.php');
    exit();
}

// Check for registration success redirect
$registrationSuccess = isset($_GET['registered']) && $_GET['registered'] == 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData = [
        'username' => trim($_POST['username'] ?? ''),
        'password' => $_POST['password'] ?? ''
    ];
    
    $username = $formData['username'];
    $password = $formData['password'];

    // Validation
    if (empty($username) || empty($password)) {
        $error = 'Please enter both username and password.';
    } else {
        try {
            // Check if user exists
            $stmt = $pdo->prepare("SELECT id, username, password, full_name, role FROM users WHERE username = ?");
            $stmt->execute([$username]);
            $user = $stmt->fetch();
            
            if ($user && password_verify($password, $user['password'])) {
                // After successful login
                $_SESSION['logged_in'] = true;
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['full_name'] = $user['full_name'];
                $_SESSION['role'] = $user['role'];

                // Log the login
                if (file_exists('audit_logger.php')) {
                    require_once 'audit_logger.php';
                    if (class_exists('AuditLogger')) {
                        $auditLogger = new AuditLogger($pdo);
                        $auditLogger->logLogin($user['id'], $user['full_name'], $user['role']);
                    }
                }

                // Set remember me cookie if checked
                if (isset($_POST['remember']) && $_POST['remember'] == 'on') {
                    setcookie('remember_user', $user['id'], time() + (7 * 24 * 60 * 60), "/");
                }

                // Redirect to dashboard
                header('Location: dashboard.php');
                exit();
            } else {
                $error = 'Invalid username or password. Please try again.';
                // Clear password on error
                $formData['password'] = '';
            }
        } catch (PDOException $e) {
            $error = 'Database error: ' . $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Login - Office Inventory System</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { 
            margin: 0; 
            padding: 0; 
            box-sizing: border-box; 
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            animation: gradientShift 15s ease infinite;
            background-size: 200% 200%;
        }

        @keyframes gradientShift {
            0% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
            100% { background-position: 0% 50%; }
        }

        .container {
            background: rgba(255, 255, 255, 0.95);
            border-radius: 20px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.15);
            width: 100%;
            max-width: 450px;
            padding: 40px;
            transform: translateY(0);
            animation: slideUp 0.6s ease-out;
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        @keyframes slideUp {
            from {
                opacity: 0;
                transform: translateY(30px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .logo { 
            text-align: center; 
            margin-bottom: 35px; 
        }

        .logo h1 { 
            color: #333; 
            font-size: 32px; 
            font-weight: 700; 
            margin-bottom: 8px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }

        .logo p { 
            color: #666; 
            font-size: 16px; 
        }

        .form-group { 
            margin-bottom: 25px; 
            position: relative;
        }

        label { 
            display: block; 
            margin-bottom: 10px; 
            color: #444; 
            font-weight: 600;
            font-size: 15px;
            transition: color 0.3s;
        }

        .input-wrapper {
            position: relative;
        }

        input[type="text"],
        input[type="password"] {
            width: 100%;
            padding: 15px 45px 15px 15px;
            border: 2px solid #e1e5e9;
            border-radius: 10px;
            font-size: 16px;
            transition: all 0.3s;
            background: #f8f9fa;
            color: #333;
        }

        input[type="text"]:focus,
        input[type="password"]:focus {
            outline: none;
            border-color: #667eea;
            background: white;
            box-shadow: 0 5px 15px rgba(102, 126, 234, 0.1);
        }

        .input-icon {
            position: absolute;
            right: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #999;
            transition: color 0.3s;
        }

        input:focus + .input-icon {
            color: #667eea;
        }

        .password-toggle {
            cursor: pointer;
            z-index: 10;
        }

        .btn {
            width: 100%;
            padding: 16px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: 10px;
            font-size: 17px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s;
            position: relative;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
        }

        .btn:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 25px rgba(102, 126, 234, 0.4);
        }

        .btn:active {
            transform: translateY(-1px);
        }

        .btn i {
            font-size: 18px;
        }

        .btn-loading {
            pointer-events: none;
            opacity: 0.8;
        }

        .btn-loading .btn-text {
            visibility: hidden;
        }

        .btn-loading::after {
            content: '';
            position: absolute;
            width: 20px;
            height: 20px;
            border: 3px solid rgba(255, 255, 255, 0.3);
            border-radius: 50%;
            border-top-color: white;
            animation: spin 0.8s linear infinite;
        }

        @keyframes spin {
            to { transform: rotate(360deg); }
        }

        .error {
            padding: 16px;
            border-radius: 10px;
            margin-bottom: 25px;
            text-align: left;
            display: flex;
            align-items: center;
            gap: 12px;
            animation: fadeIn 0.5s ease-out;
            opacity: 0;
            animation-fill-mode: forwards;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .error { 
            background: #ffefef; 
            color: #d32f2f; 
            border-left: 4px solid #d32f2f;
        }

        .message-icon {
            font-size: 20px;
        }

        .message-content {
            flex: 1;
        }

        .links-container {
            display: flex;
            justify-content: space-between;
            margin-top: 30px;
            padding-top: 20px;
            border-top: 1px solid #eee;
        }

        .register-link, .admin-link { 
            color: #667eea; 
            text-decoration: none; 
            font-weight: 500;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.3s;
            padding: 8px 16px;
            border-radius: 6px;
        }

        .register-link:hover, .admin-link:hover { 
            background: rgba(102, 126, 234, 0.1);
            transform: translateX(-3px);
        }

        .admin-link:hover {
            transform: translateX(3px);
        }

        /* Remember me checkbox */
        .remember-me {
            display: flex;
            align-items: center;
            margin-bottom: 20px;
        }

        .remember-me input[type="checkbox"] {
            width: 18px;
            height: 18px;
            margin-right: 10px;
            accent-color: #667eea;
            cursor: pointer;
        }

        .remember-me label {
            margin-bottom: 0;
            cursor: pointer;
            font-weight: 500;
            color: #555;
            font-size: 15px;
        }

        /* Responsive Design */
        @media (max-width: 480px) {
            .container {
                padding: 30px 25px;
                margin: 10px;
            }
            
            .logo h1 {
                font-size: 28px;
            }
            
            input[type="text"], input[type="password"] {
                padding: 14px 40px 14px 14px;
            }
            
            .links-container {
                flex-direction: column;
                gap: 15px;
                align-items: center;
            }
            
            .admin-link {
                justify-content: center;
            }
        }

        /* Shake animation for errors */
        @keyframes shake {
            0%, 100% { transform: translateX(0); }
            10%, 30%, 50%, 70%, 90% { transform: translateX(-5px); }
            20%, 40%, 60%, 80% { transform: translateX(5px); }
        }

        .shake {
            animation: shake 0.5s ease-in-out;
        }

        /* Welcome message */
        .welcome-message {
            text-align: center;
            margin-bottom: 30px;
            padding: 15px;
            background: rgba(102, 126, 234, 0.1);
            border-radius: 10px;
            border-left: 4px solid #667eea;
            animation: slideIn 0.6s ease-out;
        }

        @keyframes slideIn {
            from {
                opacity: 0;
                transform: translateX(-20px);
            }
            to {
                opacity: 1;
                transform: translateX(0);
            }
        }

        .welcome-message h3 {
            color: #667eea;
            margin-bottom: 5px;
            font-size: 18px;
        }

        .welcome-message p {
            color: #666;
            font-size: 14px;
        }

        /* Demo accounts section */
        .demo-accounts {
            margin-top: 30px;
            padding: 15px;
            background: #f8f9fa;
            border-radius: 10px;
            border-left: 4px solid #667eea;
            animation: fadeIn 0.8s ease-out;
        }

        .demo-accounts h3 {
            color: #444;
            margin-bottom: 12px;
            font-size: 16px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .demo-accounts h3 i {
            color: #667eea;
        }

        .demo-account {
            background: white;
            padding: 10px;
            border-radius: 6px;
            margin-bottom: 8px;
            border: 1px solid #e1e5e9;
            transition: all 0.3s;
        }

        .demo-account:hover {
            transform: translateX(5px);
            box-shadow: 0 3px 10px rgba(0,0,0,0.1);
        }

        .demo-account strong {
            color: #333;
            font-size: 14px;
        }

        .demo-account code {
            background: #e9ecef;
            padding: 2px 6px;
            border-radius: 3px;
            font-family: 'Courier New', monospace;
            font-size: 13px;
            color: #495057;
        }

        .demo-note {
            font-size: 12px;
            color: #666;
            margin-top: 10px;
            font-style: italic;
        }

        /* Forgot password */
        .forgot-password {
            text-align: right;
            margin-top: 10px;
            margin-bottom: 20px;
        }

        .forgot-password a {
            color: #667eea;
            text-decoration: none;
            font-size: 14px;
            transition: all 0.3s;
        }

        .forgot-password a:hover {
            text-decoration: underline;
            color: #5a67d8;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="logo">
            <h1><i class="fas fa-boxes"></i> Office Supplies Inventory System</h1>
            <p>Sign in to your account</p>
        </div>

        <?php if($error): ?>
            <div class="error" id="errorMessage">
                <i class="fas fa-exclamation-circle message-icon"></i>
                <div class="message-content"><?php echo htmlspecialchars($error); ?></div>
            </div>
        <?php endif; ?>

        <?php if($registrationSuccess): ?>
            <div class="welcome-message" id="welcomeMessage">
                <h3><i class="fas fa-check-circle"></i> Registration Successful!</h3>
                <p>Your account has been created. Please sign in below.</p>
            </div>
        <?php endif; ?>

        <form method="POST" action="" id="loginForm">
            <div class="form-group">
                <label for="username"><i class="fas fa-user"></i> Username</label>
                <div class="input-wrapper">
                    <input type="text" id="username" name="username" 
                           value="<?php echo htmlspecialchars($formData['username']); ?>" 
                           placeholder="Enter your username" required autofocus>
                    <i class="fas fa-user input-icon"></i>
                </div>
            </div>
            
            <div class="form-group">
                <label for="password"><i class="fas fa-lock"></i> Password</label>
                <div class="input-wrapper">
                    <input type="password" id="password" name="password" 
                           value="<?php echo htmlspecialchars($formData['password']); ?>" 
                           placeholder="Enter your password" required>
                    <i class="fas fa-eye password-toggle input-icon" id="togglePassword"></i>
                </div>
                <div class="forgot-password">
                    <a href="#" onclick="showForgotPassword()">Forgot password?</a>
                </div>
            </div>

            <div class="remember-me">
                <input type="checkbox" id="remember" name="remember">
                <label for="remember">Remember me for 7 days</label>
            </div>

            <button type="submit" class="btn" id="submitBtn">
                <i class="fas fa-sign-in-alt"></i>
                <span class="btn-text">Sign In to Dashboard</span>
            </button>
        </form>

        <div class="links-container">
            <div class="register-link">
                <a href="register.php">
                    <i class="fas fa-user-plus"></i>
                    Create Account
                </a>
            </div>
            <div class="admin-link">
                <a href="admin_login.php">
                    <i class="fas fa-user-shield"></i>
                    Admin Login
                </a>
            </div>
        </div>

        <?php 
        // Show demo accounts for localhost/development
        $isLocalhost = $_SERVER['SERVER_NAME'] == 'localhost' || $_SERVER['SERVER_NAME'] == '127.0.0.1';
        if ($isLocalhost): ?>
            <div class="demo-accounts">
                <h3><i class="fas fa-flask"></i> Demo Accounts</h3>
                <div class="demo-account">
                    <strong>Admin User:</strong><br>
                    <code>username: admin</code> | <code>password: admin123</code>
                </div>
                <div class="demo-account">
                    <strong>Regular User:</strong><br>
                    <code>username: Laila</code> | <code>password: password123</code>
                </div>
                <p class="demo-note">Note: Update passwords in database for production security.</p>
            </div>
        <?php endif; ?>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        // Password toggle visibility
        const togglePassword = document.getElementById('togglePassword');
        const passwordInput = document.getElementById('password');
        
        if (togglePassword && passwordInput) {
            togglePassword.addEventListener('click', function() {
                const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
                passwordInput.setAttribute('type', type);
                this.classList.toggle('fa-eye');
                this.classList.toggle('fa-eye-slash');
            });
        }
        
        // Form submission with loading state
        const form = document.getElementById('loginForm');
        const submitBtn = document.getElementById('submitBtn');
        
        if (form && submitBtn) {
            form.addEventListener('submit', function(e) {
                // Validate all fields are filled
                const inputs = form.querySelectorAll('input[required]');
                let isValid = true;
                
                inputs.forEach(input => {
                    if (!input.value.trim()) {
                        isValid = false;
                        input.style.borderColor = '#ff4757';
                        input.classList.add('shake');
                        setTimeout(() => input.classList.remove('shake'), 500);
                    } else {
                        input.style.borderColor = '#e1e5e9';
                    }
                });
                
                if (!isValid) {
                    e.preventDefault();
                    // Show error message if not already present
                    const errorDiv = document.getElementById('errorMessage');
                    if (!errorDiv) {
                        const container = form.parentNode;
                        const errorMsg = document.createElement('div');
                        errorMsg.className = 'error';
                        errorMsg.id = 'errorMessage';
                        errorMsg.innerHTML = `
                            <i class="fas fa-exclamation-circle message-icon"></i>
                            <div class="message-content">Please fill in all required fields.</div>
                        `;
                        container.insertBefore(errorMsg, form);
                        
                        // Remove error after 5 seconds
                        setTimeout(() => {
                            errorMsg.style.opacity = '0';
                            setTimeout(() => errorMsg.remove(), 300);
                        }, 5000);
                    }
                    return;
                }
                
                // Show loading state
                submitBtn.classList.add('btn-loading');
                submitBtn.disabled = true;
                
                // Set remember me cookie if checked
                const rememberCheckbox = document.getElementById('remember');
                if (rememberCheckbox && rememberCheckbox.checked) {
                    // Cookie will be set by PHP
                }
                
                // Simulate processing (for demo purposes)
                setTimeout(() => {
                    if (!form.hasAttribute('data-submitted')) {
                        submitBtn.classList.remove('btn-loading');
                        submitBtn.disabled = false;
                    }
                }, 3000);
                
                // Prevent double submission
                form.setAttribute('data-submitted', 'true');
            });
        }
        
        // Auto-hide error message after 5 seconds
        const errorMessage = document.getElementById('errorMessage');
        if (errorMessage) {
            setTimeout(() => {
                errorMessage.style.opacity = '0';
                setTimeout(() => {
                    if (errorMessage.parentNode) {
                        errorMessage.parentNode.removeChild(errorMessage);
                    }
                }, 300);
            }, 5000);
        }
        
        // Auto-hide welcome message after 8 seconds
        const welcomeMessage = document.getElementById('welcomeMessage');
        if (welcomeMessage) {
            setTimeout(() => {
                welcomeMessage.style.opacity = '0';
                setTimeout(() => {
                    if (welcomeMessage.parentNode) {
                        welcomeMessage.parentNode.removeChild(welcomeMessage);
                    }
                }, 300);
            }, 8000);
        }
        
        // Auto-focus username field
        const usernameField = document.getElementById('username');
        if (usernameField && !usernameField.value) {
            usernameField.focus();
        }
        
        // Input field focus effects
        const inputs = document.querySelectorAll('input[type="text"], input[type="password"]');
        inputs.forEach(input => {
            // Clear error styling on input
            input.addEventListener('input', function() {
                this.style.borderColor = '#e1e5e9';
                const errorDiv = document.getElementById('errorMessage');
                if (errorDiv) {
                    errorDiv.style.opacity = '0';
                    setTimeout(() => {
                        if (errorDiv.parentNode) {
                            errorDiv.parentNode.removeChild(errorDiv);
                        }
                    }, 300);
                }
            });
            
            // Add focus animation
            input.addEventListener('focus', function() {
                this.parentNode.style.transform = 'scale(1.02)';
            });
            
            input.addEventListener('blur', function() {
                this.parentNode.style.transform = 'scale(1)';
            });
        });
        
        // Check for remember me cookie
        function getCookie(name) {
            const value = `; ${document.cookie}`;
            const parts = value.split(`; ${name}=`);
            if (parts.length === 2) return parts.pop().split(';').shift();
        }
        
        const rememberCookie = getCookie('remember_user');
        if (rememberCookie) {
            const rememberCheckbox = document.getElementById('remember');
            if (rememberCheckbox) {
                rememberCheckbox.checked = true;
            }
        }
        
        // Add enter key submission
        form.addEventListener('keypress', function(e) {
            if (e.key === 'Enter' && !submitBtn.disabled) {
                submitBtn.click();
            }
        });
        
        // Demo credentials auto-fill for testing (remove in production)
        const isLocalhost = window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
        if (isLocalhost) {
            // Add click event to demo accounts for easy testing
            const demoAccounts = document.querySelectorAll('.demo-account');
            demoAccounts.forEach(account => {
                account.style.cursor = 'pointer';
                account.addEventListener('click', function() {
                    const text = this.textContent;
                    if (text.includes('Admin')) {
                        usernameField.value = 'admin';
                        passwordInput.value = 'admin123';
                    } else if (text.includes('Regular')) {
                        usernameField.value = 'Laila';
                        passwordInput.value = 'password123';
                    }
                    
                    // Visual feedback
                    this.style.background = '#e8f4ff';
                    setTimeout(() => {
                        this.style.background = 'white';
                    }, 1000);
                });
            });
            
            // Quick test button (optional, remove in production)
            const quickTestBtn = document.createElement('button');
            quickTestBtn.type = 'button';
            quickTestBtn.innerHTML = '<i class="fas fa-bolt"></i> Quick Test';
            quickTestBtn.style.cssText = `
                width: 100%;
                padding: 10px;
                background: linear-gradient(135deg, #4CAF50 0%, #45a049 100%);
                color: white;
                border: none;
                border-radius: 8px;
                margin-top: 15px;
                font-weight: 600;
                cursor: pointer;
                display: flex;
                align-items: center;
                justify-content: center;
                gap: 8px;
                transition: all 0.3s;
            `;
            quickTestBtn.onmouseover = () => quickTestBtn.style.transform = 'translateY(-2px)';
            quickTestBtn.onmouseout = () => quickTestBtn.style.transform = 'translateY(0)';
            
            quickTestBtn.addEventListener('click', function() {
                usernameField.value = 'Laila';
                passwordInput.value = 'password123';
                this.innerHTML = '<i class="fas fa-check"></i> Credentials Filled';
                this.style.background = 'linear-gradient(135deg, #2196F3 0%, #1976D2 100%)';
                
                setTimeout(() => {
                    this.innerHTML = '<i class="fas fa-bolt"></i> Quick Test';
                    this.style.background = 'linear-gradient(135deg, #4CAF50 0%, #45a049 100%)';
                }, 2000);
            });
            
            const demoSection = document.querySelector('.demo-accounts');
            if (demoSection) {
                demoSection.appendChild(quickTestBtn);
            }
        }
    });
    
    function showForgotPassword() {
        alert('Forgot Password Feature:\n\nPlease contact your system administrator to reset your password.\n\nFor security reasons, password resets require administrative approval.');
        return false;
    }
    </script>
</body>
</html>