<?php
session_start();
require_once 'config/database.php';

$error = '';
$success = '';
$formData = [
    'full_name' => '',
    'username' => '',
    'password' => '',
    'confirm_password' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData = [
        'full_name' => trim($_POST['full_name'] ?? ''),
        'username' => trim($_POST['username'] ?? ''),
        'password' => $_POST['password'] ?? '',
        'confirm_password' => $_POST['confirm_password'] ?? ''
    ];
    
    $username = $formData['username'];
    $password = $formData['password'];
    $confirm_password = $formData['confirm_password'];
    $full_name = $formData['full_name'];
    $role = 'user'; // Default role for new registrations

    // Validation
    if (empty($username) || empty($password) || empty($confirm_password) || empty($full_name)) {
        $error = 'Please fill in all required fields.';
    } elseif ($password !== $confirm_password) {
        $error = 'Passwords do not match. Please try again.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } elseif (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
        $error = 'Username can only contain letters, numbers, and underscores.';
    } else {
        try {
            // Check if username already exists
            $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
            $stmt->execute([$username]);
            
            if ($stmt->rowCount() > 0) {
                $error = 'Username already exists. Please choose a different one.';
            } else {
                // Hash password
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                
                // Insert new user
                $stmt = $pdo->prepare("INSERT INTO users (username, password, full_name, role) VALUES (?, ?, ?, ?)");
                $stmt->execute([$username, $hashed_password, $full_name, $role]);
                
                $success = 'Registration successful! Your account has been created.';
                
                // Clear form on success
                $formData = [
                    'full_name' => '',
                    'username' => '',
                    'password' => '',
                    'confirm_password' => ''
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
    <title>User Registration - Office Inventory System</title>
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
            max-width: 500px;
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

        .login-link { 
            text-align: center; 
            margin-top: 30px; 
            padding-top: 20px;
            border-top: 1px solid #eee;
            color: #666;
        }

        .login-link a { 
            color: #667eea; 
            text-decoration: none; 
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.3s;
            padding: 8px 16px;
            border-radius: 6px;
        }

        .login-link a:hover { 
            background: rgba(102, 126, 234, 0.1);
            transform: translateX(3px);
        }

        /* Password match indicator */
        .password-match {
            height: 4px;
            margin-top: 8px;
            border-radius: 2px;
            background: #eee;
            overflow: hidden;
            transition: all 0.3s;
        }

        .match-fill {
            height: 100%;
            width: 0%;
            border-radius: 2px;
            transition: all 0.3s;
        }

        .match-valid { background: #2ed573; }
        .match-invalid { background: #ff4757; }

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

        /* Password requirements */
        .requirements {
            margin-top: 10px;
            padding: 12px;
            background: #f8f9fa;
            border-radius: 8px;
            border-left: 4px solid #667eea;
        }

        .requirements h4 {
            color: #444;
            margin-bottom: 8px;
            font-size: 14px;
            font-weight: 600;
        }

        .requirements ul {
            list-style: none;
            padding-left: 0;
        }

        .requirements li {
            font-size: 13px;
            color: #666;
            margin-bottom: 5px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .requirements li i {
            font-size: 12px;
        }

        .requirement-met {
            color: #2ed573;
        }

        .requirement-not-met {
            color: #ff4757;
        }

        /* Terms checkbox */
        .terms-checkbox {
            display: flex;
            align-items: center;
            margin-bottom: 25px;
            padding: 12px;
            background: #f8f9fa;
            border-radius: 8px;
        }

        .terms-checkbox input[type="checkbox"] {
            width: 18px;
            height: 18px;
            margin-right: 12px;
            accent-color: #667eea;
            cursor: pointer;
        }

        .terms-checkbox label {
            margin-bottom: 0;
            cursor: pointer;
            font-weight: 500;
            color: #555;
            font-size: 14px;
            line-height: 1.4;
        }

        .terms-checkbox a {
            color: #667eea;
            text-decoration: none;
            font-weight: 600;
        }

        .terms-checkbox a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="logo">
            <h1><i class="fas fa-user-plus"></i> User Registration</h1>
            <p>Create your personal account</p>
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
                        You can now <a href="login.php" style="color: #2e7d32; font-weight: 600;">login here</a>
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
                <div class="password-requirements">
                    <small>Only letters, numbers, and underscores allowed</small>
                </div>
            </div>

            <div class="form-group">
                <label for="password"><i class="fas fa-lock"></i> Password</label>
                <div class="input-wrapper">
                    <input type="password" id="password" name="password" 
                           value="<?php echo htmlspecialchars($formData['password']); ?>" 
                           placeholder="Create a strong password" required>
                    <i class="fas fa-eye password-toggle input-icon" id="togglePassword"></i>
                </div>
                <div class="password-strength">
                    <div class="strength-fill" id="passwordStrength"></div>
                </div>
            </div>

            <div class="form-group">
                <label for="confirm_password"><i class="fas fa-lock"></i> Confirm Password</label>
                <div class="input-wrapper">
                    <input type="password" id="confirm_password" name="confirm_password" 
                           value="<?php echo htmlspecialchars($formData['confirm_password']); ?>" 
                           placeholder="Re-enter your password" required>
                    <i class="fas fa-eye password-toggle input-icon" id="toggleConfirmPassword"></i>
                </div>
                <div class="password-match">
                    <div class="match-fill" id="passwordMatch"></div>
                </div>
            </div>

            <div class="requirements">
                <h4>Password Requirements:</h4>
                <ul>
                    <li id="req-length"><i class="fas fa-circle" id="length-icon"></i> At least 6 characters</li>
                    <li id="req-match"><i class="fas fa-circle" id="match-icon"></i> Passwords must match</li>
                    <li id="req-strength"><i class="fas fa-circle" id="strength-icon"></i> Medium or strong password</li>
                </ul>
            </div>

            <div class="terms-checkbox">
                <input type="checkbox" id="terms" name="terms" required>
                <label for="terms">
                    I agree to the <a href="#" onclick="showTerms()">Terms of Service</a> and 
                    <a href="#" onclick="showPrivacy()">Privacy Policy</a>
                </label>
            </div>

            <button type="submit" class="btn" id="submitBtn">
                <i class="fas fa-user-plus"></i>
                <span class="btn-text">Create Account</span>
            </button>
        </form>

        <div class="login-link">
            Already have an account? 
            <a href="login.php">
                <i class="fas fa-sign-in-alt"></i>
                Login here
            </a>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        // Password toggle visibility
        const togglePassword = document.getElementById('togglePassword');
        const toggleConfirmPassword = document.getElementById('toggleConfirmPassword');
        const passwordInput = document.getElementById('password');
        const confirmPasswordInput = document.getElementById('confirm_password');
        
        function setupPasswordToggle(toggleElement, inputElement) {
            if (toggleElement && inputElement) {
                toggleElement.addEventListener('click', function() {
                    const type = inputElement.getAttribute('type') === 'password' ? 'text' : 'password';
                    inputElement.setAttribute('type', type);
                    this.classList.toggle('fa-eye');
                    this.classList.toggle('fa-eye-slash');
                });
            }
        }
        
        setupPasswordToggle(togglePassword, passwordInput);
        setupPasswordToggle(toggleConfirmPassword, confirmPasswordInput);
        
        // Password strength indicator
        const passwordField = document.getElementById('password');
        const strengthBar = document.getElementById('passwordStrength');
        const lengthIcon = document.getElementById('length-icon');
        const strengthIcon = document.getElementById('strength-icon');
        
        if (passwordField && strengthBar) {
            passwordField.addEventListener('input', function() {
                const password = this.value;
                let strength = 0;
                
                // Check length
                const hasLength = password.length >= 6;
                if (hasLength) strength++;
                
                // Check uppercase
                const hasUppercase = /[A-Z]/.test(password);
                if (hasUppercase) strength++;
                
                // Check numbers
                const hasNumbers = /[0-9]/.test(password);
                if (hasNumbers) strength++;
                
                // Check special characters
                const hasSpecial = /[^A-Za-z0-9]/.test(password);
                if (hasSpecial) strength++;
                
                let width = 0;
                let color = '';
                let strengthText = '';
                
                switch(strength) {
                    case 0:
                        width = 0;
                        color = '#ff4757';
                        strengthText = 'Weak';
                        break;
                    case 1:
                        width = 25;
                        color = '#ff4757';
                        strengthText = 'Weak';
                        break;
                    case 2:
                        width = 50;
                        color = '#ffa502';
                        strengthText = 'Medium';
                        break;
                    case 3:
                        width = 75;
                        color = '#2ed573';
                        strengthText = 'Strong';
                        break;
                    case 4:
                        width = 100;
                        color = '#2ed573';
                        strengthText = 'Very Strong';
                        break;
                }
                
                strengthBar.style.width = width + '%';
                strengthBar.style.backgroundColor = color;
                strengthBar.className = 'strength-fill ' + 
                    (strength < 2 ? 'strength-weak' : 
                     strength < 3 ? 'strength-medium' : 'strength-strong');
                
                // Update requirement icons
                updateRequirementIcons();
            });
        }
        
        // Password match indicator
        function updatePasswordMatch() {
            const password = passwordField.value;
            const confirm = confirmPasswordInput.value;
            const matchBar = document.getElementById('passwordMatch');
            const matchIcon = document.getElementById('match-icon');
            
            if (password && confirm) {
                if (password === confirm) {
                    matchBar.style.width = '100%';
                    matchBar.className = 'match-fill match-valid';
                    if (matchIcon) {
                        matchIcon.className = 'fas fa-check-circle requirement-met';
                    }
                } else {
                    matchBar.style.width = '50%';
                    matchBar.className = 'match-fill match-invalid';
                    if (matchIcon) {
                        matchIcon.className = 'fas fa-times-circle requirement-not-met';
                    }
                }
            } else {
                matchBar.style.width = '0%';
                if (matchIcon) {
                    matchIcon.className = 'fas fa-circle';
                }
            }
        }
        
        passwordField.addEventListener('input', updatePasswordMatch);
        confirmPasswordInput.addEventListener('input', updatePasswordMatch);
        
        // Update requirement icons
        function updateRequirementIcons() {
            const password = passwordField.value;
            
            // Length requirement
            if (lengthIcon) {
                if (password.length >= 6) {
                    lengthIcon.className = 'fas fa-check-circle requirement-met';
                } else if (password.length > 0) {
                    lengthIcon.className = 'fas fa-times-circle requirement-not-met';
                } else {
                    lengthIcon.className = 'fas fa-circle';
                }
            }
            
            // Strength requirement
            if (strengthIcon) {
                const hasUppercase = /[A-Z]/.test(password);
                const hasNumbers = /[0-9]/.test(password);
                const hasSpecial = /[^A-Za-z0-9]/.test(password);
                
                if (password.length >= 6 && (hasUppercase || hasNumbers || hasSpecial)) {
                    strengthIcon.className = 'fas fa-check-circle requirement-met';
                } else if (password.length > 0) {
                    strengthIcon.className = 'fas fa-times-circle requirement-not-met';
                } else {
                    strengthIcon.className = 'fas fa-circle';
                }
            }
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
                
                // Check password match
                if (passwordField.value !== confirmPasswordInput.value) {
                    isValid = false;
                    passwordField.style.borderColor = '#ff4757';
                    confirmPasswordInput.style.borderColor = '#ff4757';
                    passwordField.classList.add('shake');
                    confirmPasswordInput.classList.add('shake');
                    setTimeout(() => {
                        passwordField.classList.remove('shake');
                        confirmPasswordInput.classList.remove('shake');
                    }, 500);
                }
                
                // Check terms agreement
                const termsCheckbox = document.getElementById('terms');
                if (!termsCheckbox.checked) {
                    isValid = false;
                    termsCheckbox.parentElement.style.border = '2px solid #ff4757';
                    termsCheckbox.parentElement.classList.add('shake');
                    setTimeout(() => termsCheckbox.parentElement.classList.remove('shake'), 500);
                } else {
                    termsCheckbox.parentElement.style.border = 'none';
                }
                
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
                            <div class="message-content">Please fix the errors in the form.</div>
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
                if (errorDiv && errorDiv.textContent.includes('fix the errors')) {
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
        
        // Auto-focus first field
        const firstField = document.getElementById('full_name');
        if (firstField && !firstField.value) {
            firstField.focus();
        }
    });
    
    function showTerms() {
        alert('Terms of Service: By creating an account, you agree to use this system responsibly and in accordance with company policies.');
        return false;
    }
    
    function showPrivacy() {
        alert('Privacy Policy: Your personal information will be protected and used only for system authentication purposes.');
        return false;
    }
    </script>
</body>
</html>