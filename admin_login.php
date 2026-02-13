<?php
session_start();
require_once 'config/database.php';

$error = '';
$formData = [
    'username' => '',
    'password' => ''
];

// Check if user is already logged in and redirect
if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true && $_SESSION['role'] === 'admin') {
    header('Location: admin_dashboard.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Store form data for repopulation
    $formData = [
        'username' => trim($_POST['username'] ?? ''),
        'password' => $_POST['password'] ?? ''
    ];
    
    $username = $formData['username'];
    $password = $formData['password'];

    if (empty($username) || empty($password)) {
        $error = 'Please enter both username and password.';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT id, username, password, full_name, role FROM users WHERE username = ?");
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            // Ensure only admins can log in here
            if ($user && $user['role'] === 'admin' && password_verify($password, $user['password'])) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['full_name'] = $user['full_name'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['logged_in'] = true;
                $_SESSION['login_time'] = time();

                // Set a success flash message
                $_SESSION['login_success'] = true;
                
                header('Location: admin_dashboard.php');
                exit();
            } else {
                $error = 'Invalid admin username or password.';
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
<title>Admin Login - Office Inventory</title>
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

input[type="text"], input[type="password"] {
    width: 100%;
    padding: 15px 45px 15px 15px;
    border: 2px solid #e1e5e9;
    border-radius: 10px;
    font-size: 16px;
    transition: all 0.3s;
    background: #f8f9fa;
    color: #333;
}

input[type="text"]:focus, input[type="password"]:focus { 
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

.back-link a, .register-link a { 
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

.back-link a:hover, .register-link a:hover { 
    background: rgba(102, 126, 234, 0.1);
    transform: translateX(-3px);
}

.register-link a:hover {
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
    
    .register-link a {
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
</style>
</head>
<body>
<div class="container">
    <div class="logo">
        <h1><i class="fas fa-user-shield"></i> Admin Login</h1>
        <p>Sign in to your administrative account</p>
    </div>

    <?php if($error): ?>
        <div class="error" id="errorMessage">
            <i class="fas fa-exclamation-circle message-icon"></i>
            <div class="message-content"><?php echo htmlspecialchars($error); ?></div>
        </div>
    <?php endif; ?>

    <?php 
    // Display welcome message if coming from successful registration
    if (isset($_GET['registered']) && $_GET['registered'] == 'success'): ?>
        <div class="welcome-message">
            <h3><i class="fas fa-check-circle"></i> Registration Successful!</h3>
            <p>Your admin account has been created. Please sign in below.</p>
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
        <div class="back-link">
            <a href="login.php">
                <i class="fas fa-arrow-left"></i>
                Back to User Login
            </a>
        </div>
        <div class="register-link">
            <a href="admin_register.php">
                <i class="fas fa-user-plus"></i>
                Create Admin Account
            </a>
        </div>
    </div>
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
                // Set a cookie for 7 days
                document.cookie = "remember_admin=true; max-age=" + (7 * 24 * 60 * 60) + "; path=/";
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
    
    const rememberCookie = getCookie('remember_admin');
    if (rememberCookie === 'true') {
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
    
    // Demo credentials hint (remove in production)
    const isLocalhost = window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
    if (isLocalhost) {
        const demoHint = document.createElement('div');
        demoHint.className = 'welcome-message';
        demoHint.style.marginTop = '20px';
        demoHint.style.fontSize = '12px';
        demoHint.innerHTML = `
            <h3><i class="fas fa-info-circle"></i> Demo Hint</h3>
            <p>Use admin credentials from your database</p>
        `;
        const container = document.querySelector('.container');
        container.appendChild(demoHint);
        
        // Auto-fill demo credentials for testing (remove in production)
        setTimeout(() => {
            if (!usernameField.value && !passwordInput.value) {
                // You can add demo auto-fill here if needed
            }
        }, 1000);
    }
});
</script>
</body>
</html>