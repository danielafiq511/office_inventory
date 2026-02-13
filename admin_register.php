<?php
session_start();
require_once 'config/database.php';

$passkey = 'OSIS2526';
$error = '';
$success = '';
$formData = [
    'full_name' => '',
    'username' => '',
    'password' => '',
    'passkey' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Store form data for repopulation
    $formData = [
        'full_name' => trim($_POST['full_name'] ?? ''),
        'username' => trim($_POST['username'] ?? ''),
        'password' => $_POST['password'] ?? '',
        'passkey' => trim($_POST['passkey'] ?? '')
    ];
    
    $username = $formData['username'];
    $password = $formData['password'];
    $full_name = $formData['full_name'];
    $entered_passkey = $formData['passkey'];

    if (empty($username) || empty($password) || empty($full_name) || empty($entered_passkey)) {
        $error = 'Please fill in all fields.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } elseif ($entered_passkey !== $passkey) {
        $error = 'Invalid registration passkey.';
    } else {
        try {
            // Check if username already exists
            $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
            $stmt->execute([$username]);
            if ($stmt->fetch()) {
                $error = 'Username already exists. Choose another.';
            } else {
                // Insert new admin account
                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO users (username, password, full_name, role) VALUES (?, ?, ?, 'admin')");
                $stmt->execute([$username, $hashedPassword, $full_name]);
                $success = 'Admin account created successfully!';
                // Clear form data on success
                $formData = [
                    'full_name' => '',
                    'username' => '',
                    'password' => '',
                    'passkey' => ''
                ];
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
<title>Admin Registration - Office Inventory</title>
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

.password-strength {
    height: 4px;
    margin-top: 8px;
    border-radius: 2px;
    background: #eee;
    overflow: hidden;
    transition: all 0.3s;
}

.strength-fill {
    height: 100%;
    width: 0%;
    border-radius: 2px;
    transition: all 0.3s;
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

.error, .success {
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

.success { 
    background: #f0fff4; 
    color: #2e7d32; 
    border-left: 4px solid #2e7d32;
}

.message-icon {
    font-size: 20px;
}

.message-content {
    flex: 1;
}

.back-link { 
    text-align: center; 
    margin-top: 30px; 
    padding-top: 20px;
    border-top: 1px solid #eee;
}

.back-link a { 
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

.back-link a:hover { 
    background: rgba(102, 126, 234, 0.1);
    transform: translateX(-3px);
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
}

/* Password strength colors */
.strength-weak { background: #ff4757; }
.strength-medium { background: #ffa502; }
.strength-strong { background: #2ed573; }

/* Shake animation for errors */
@keyframes shake {
    0%, 100% { transform: translateX(0); }
    10%, 30%, 50%, 70%, 90% { transform: translateX(-5px); }
    20%, 40%, 60%, 80% { transform: translateX(5px); }
}

.shake {
    animation: shake 0.5s ease-in-out;
}
</style>
</head>
<body>
<div class="container">
    <div class="logo">
        <h1><i class="fas fa-user-shield"></i> Admin Registration</h1>
        <p>Create a new administrative account</p>
    </div>

    <?php if($error): ?>
        <div class="error" id="errorMessage">
            <i class="fas fa-exclamation-circle message-icon"></i>
            <div class="message-content"><?php echo htmlspecialchars($error); ?></div>
        </div>
    <?php endif; ?>
    
    <?php if($success): ?>
        <div class="success" id="successMessage">
            <i class="fas fa-check-circle message-icon"></i>
            <div class="message-content">
                <?php echo htmlspecialchars($success); ?>
                <div style="margin-top: 8px; font-size: 14px;">
                    You can now <a href="admin_login.php" style="color: #2e7d32; font-weight: 600;">login here</a>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <form method="POST" action="" id="registrationForm">
        <div class="form-group">
            <label for="full_name"><i class="fas fa-user"></i> Full Name</label>
            <div class="input-wrapper">
                <input type="text" id="full_name" name="full_name" 
                       value="<?php echo htmlspecialchars($formData['full_name']); ?>" 
                       placeholder="Enter your full name" required>
                <i class="fas fa-user input-icon"></i>
            </div>
        </div>
        
        <div class="form-group">
            <label for="username"><i class="fas fa-at"></i> Username</label>
            <div class="input-wrapper">
                <input type="text" id="username" name="username" 
                       value="<?php echo htmlspecialchars($formData['username']); ?>" 
                       placeholder="Choose a username" required>
                <i class="fas fa-at input-icon"></i>
            </div>
        </div>
        
        <div class="form-group">
            <label for="password"><i class="fas fa-lock"></i> Password</label>
            <div class="input-wrapper">
                <input type="password" id="password" name="password" 
                       value="<?php echo htmlspecialchars($formData['password']); ?>" 
                       placeholder="Enter a strong password" required>
                <i class="fas fa-eye password-toggle input-icon" id="togglePassword"></i>
            </div>
            <div class="password-strength">
                <div class="strength-fill" id="passwordStrength"></div>
            </div>
        </div>
        
        <div class="form-group">
            <label for="passkey"><i class="fas fa-key"></i> Registration Passkey</label>
            <div class="input-wrapper">
                <input type="text" id="passkey" name="passkey" 
                       value="<?php echo htmlspecialchars($formData['passkey']); ?>" 
                       placeholder="Enter the secret passkey" required>
                <i class="fas fa-key input-icon"></i>
            </div>
        </div>

        <button type="submit" class="btn" id="submitBtn">
            <i class="fas fa-user-plus"></i>
            <span class="btn-text">Register Admin Account</span>
        </button>
    </form>

    <div class="back-link">
        <a href="admin_login.php">
            <i class="fas fa-arrow-left"></i>
            Back to Admin Login
        </a>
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
    
    // Password strength indicator
    const passwordField = document.getElementById('password');
    const strengthBar = document.getElementById('passwordStrength');
    
    if (passwordField && strengthBar) {
        passwordField.addEventListener('input', function() {
            const password = this.value;
            let strength = 0;
            
            if (password.length >= 8) strength++;
            if (/[A-Z]/.test(password)) strength++;
            if (/[0-9]/.test(password)) strength++;
            if (/[^A-Za-z0-9]/.test(password)) strength++;
            
            let width = 0;
            let color = '';
            
            switch(strength) {
                case 0:
                    width = 0;
                    color = '#ff4757';
                    break;
                case 1:
                    width = 25;
                    color = '#ff4757';
                    break;
                case 2:
                    width = 50;
                    color = '#ffa502';
                    break;
                case 3:
                    width = 75;
                    color = '#2ed573';
                    break;
                case 4:
                    width = 100;
                    color = '#2ed573';
                    break;
            }
            
            strengthBar.style.width = width + '%';
            strengthBar.style.backgroundColor = color;
            strengthBar.className = 'strength-fill ' + 
                (strength < 2 ? 'strength-weak' : 
                 strength < 3 ? 'strength-medium' : 'strength-strong');
        });
    }
    
    // Form submission with loading state
    const form = document.getElementById('registrationForm');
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
                // Show error message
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
    
    // Auto-hide success message after 8 seconds
    const successMessage = document.getElementById('successMessage');
    if (successMessage) {
        setTimeout(() => {
            successMessage.style.opacity = '0';
            setTimeout(() => {
                if (successMessage.parentNode) {
                    successMessage.parentNode.removeChild(successMessage);
                }
            }, 300);
        }, 8000);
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
    
    // Input field focus effects
    const inputs = document.querySelectorAll('input[type="text"], input[type="password"]');
    inputs.forEach(input => {
        // Clear error styling on input
        input.addEventListener('input', function() {
            this.style.borderColor = '#e1e5e9';
            const errorDiv = document.getElementById('errorMessage');
            if (errorDiv && errorDiv.textContent.includes('fill in all')) {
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
});
</script>
</body>
</html>