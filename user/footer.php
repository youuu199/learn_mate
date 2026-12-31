<?php
$rootBasePath = $basePath ?? '';
$footerCurrentPath = rtrim(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')), '/');
if (!function_exists('footer_active')) {
    function footer_active(string $path, string $rootBasePath, string $currentPath): string
    {
        return ($rootBasePath . $path) === $currentPath ? 'text-white font-semibold' : '';
    }
}
?>
<!-- Footer -->
<footer class="bg-gray-900 text-gray-400 py-12">
    <div class="max-w-6xl mx-auto grid gap-8 sm:grid-cols-2 md:grid-cols-4 px-6">
        <div>
            <h3 class="text-white font-bold text-xl mb-3">Learn Mate</h3>
            <p>Empowering learners worldwide with high-quality online education.</p>
        </div>
        <div>
            <h4 class="text-white font-semibold mb-3">Quick Links</h4>
            <ul class="space-y-2">
                <li><a href="<?php echo e($rootBasePath . '/user/courses.php'); ?>" class="hover:text-white <?php echo e(footer_active('/user/courses.php', $rootBasePath, $footerCurrentPath)); ?>">Courses</a></li>
                <li><a href="<?php echo e($rootBasePath . '/user/about.php'); ?>" class="hover:text-white <?php echo e(footer_active('/user/about.php', $rootBasePath, $footerCurrentPath)); ?>">About</a></li>
                <li><a href="<?php echo e($rootBasePath . '/user/contact.php'); ?>" class="hover:text-white <?php echo e(footer_active('/user/contact.php', $rootBasePath, $footerCurrentPath)); ?>">Contact</a></li>
            </ul>
        </div>
        <div>
            <h4 class="text-white font-semibold mb-3">Info</h4>
            <ul class="space-y-2">
                <li><a href="<?php echo e($rootBasePath . '/user/about.php'); ?>" class="hover:text-white <?php echo e(footer_active('/user/about.php', $rootBasePath, $footerCurrentPath)); ?>">About Us</a></li>
                <li><a href="<?php echo e($rootBasePath . '/user/contact.php'); ?>" class="hover:text-white <?php echo e(footer_active('/user/contact.php', $rootBasePath, $footerCurrentPath)); ?>">Contact</a></li>
                <li><a href="<?php echo e($rootBasePath . '/user/privacy-policy.php'); ?>" class="hover:text-white <?php echo e(footer_active('/user/privacy-policy.php', $rootBasePath, $footerCurrentPath)); ?>">Privacy Policy</a></li>
                <li><a href="<?php echo e($rootBasePath . '/user/cookies-policy.php'); ?>" class="hover:text-white <?php echo e(footer_active('/user/cookies-policy.php', $rootBasePath, $footerCurrentPath)); ?>">Cookies Policy</a></li>
            </ul>
        </div>
        <div>
            <h4 class="text-white font-semibold mb-3">Follow Us</h4>
            <div class="flex space-x-4 text-xl">
                <a href="#" class="hover:text-white" aria-label="Website">&#127760;</a>
                <a href="#" class="hover:text-white" aria-label="Twitter">&#128038;</a>
                <a href="#" class="hover:text-white" aria-label="Instagram">&#128248;</a>
                <a href="#" class="hover:text-white" aria-label="LinkedIn">&#128188;</a>
            </div>
        </div>
    </div>
    <p class="text-center text-gray-500 mt-10">&copy; <?php echo date('Y'); ?> Learn Mate. All Rights Reserved.</p>
</footer>

<div id="cookie-banner"
    class="fixed bottom-4 left-4 right-4 md:left-8 md:right-auto md:max-w-xl bg-gray-900 text-gray-100 p-4 rounded-xl shadow-lg hidden"
    style="z-index:70;">
    <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
        <p class="text-sm">
            We use cookies to improve your experience. By using Learn Mate, you agree to our
            <a href="<?php echo e($rootBasePath . '/user/cookies-policy.php'); ?>" class="underline hover:text-white">Cookies Policy</a>.
        </p>
        <div class="flex gap-2">
            <button type="button" id="cookie-accept" class="bg-indigo-600 text-white px-4 py-2 rounded-lg text-sm hover:bg-indigo-700 transition">Accept</button>
            <button type="button" id="cookie-dismiss" class="bg-gray-700 text-white px-4 py-2 rounded-lg text-sm hover:bg-gray-600 transition">Dismiss</button>
        </div>
    </div>
</div>

<script>
    function toggleModal(id) {
        var modal = document.getElementById(id);
        if (!modal) return;
        modal.classList.toggle('hidden');
        modal.classList.toggle('flex');
    }

    function ensureModalOpen(id) {
        var modal = document.getElementById(id);
        if (!modal) return;
        modal.classList.remove('hidden');
        modal.classList.add('flex');
    }

    window.showAlertInModal = function (modalId, message, type) {
        var modal = document.getElementById(modalId);
        if (!modal) return;
        var container = modal.querySelector('.bg-white') || modal.querySelector('div');
        var alertEl = document.createElement('div');
        alertEl.className = 'mb-3 px-4 py-2 rounded text-sm transition-opacity duration-300 ' +
            (type === 'error' ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700');
        alertEl.textContent = message;
        if (container) container.prepend(alertEl);
        ensureModalOpen(modalId);
        setTimeout(function () {
            alertEl.classList.add('opacity-0');
            setTimeout(function () { alertEl.remove(); }, 300);
        }, 3500);
    };

    document.addEventListener('DOMContentLoaded', function () {
        var alertBox = document.getElementById('flash-alert');
        if (alertBox) {
            setTimeout(function () {
                alertBox.classList.add('opacity-0');
                setTimeout(function () { alertBox.classList.add('hidden'); }, 300);
            }, 3500);
        }

        // Handle auth query params while preserving unrelated params (e.g. class_id).
        var url;
        try {
            url = new URL(window.location.href);
        } catch (err) {
            url = null;
        }
        if (url) {
            var params = url.searchParams;
            var changed = false;

            var reg = params.get('register');
            if (reg) {
                var regMsgs = {
                    missing: ['Please fill in all required fields.', 'error'],
                    exists: ['An account with that email already exists.', 'error'],
                    csrf: ['Security check failed. Please try again.', 'error'],
                    invalid_name: ['Name must be between 2 and 255 characters.', 'error'],
                    invalid_phone: ['Please enter a valid phone number.', 'error'],
                    invalid_email: ['Please enter a valid email address.', 'error'],
                    weak_password: ['Password must be at least 8 chars and include 1 uppercase, 1 lowercase, and 1 symbol.', 'error'],
                    password_mismatch: ['Passwords do not match. Please retype them.', 'error'],
                    error: ['Unable to create account right now.', 'error']
                };
                if (reg === 'open') {
                    ensureModalOpen('register-modal');
                } else if (reg === 'success') {
                    window.showAlertInModal('login-modal', 'Registration successful. Please log in.', 'success');
                } else if (regMsgs[reg]) {
                    window.showAlertInModal('register-modal', regMsgs[reg][0], regMsgs[reg][1]);
                }
                params.delete('register');
                changed = true;
            }

            var login = params.get('login');
            if (login) {
                var loginMsgs = {
                    missing: ['Please provide both email and password.', 'error'],
                    invalid: ['Invalid email or password. Please try again.', 'error'],
                    csrf: ['Security check failed. Please try again.', 'error'],
                    locked: ['Too many failed attempts. Try again later.', 'error'],
                    required: ['Please login to continue.', 'error']
                };
                if (login === 'open') {
                    ensureModalOpen('login-modal');
                } else if (loginMsgs[login]) {
                    window.showAlertInModal('login-modal', loginMsgs[login][0], loginMsgs[login][1]);
                }
                params.delete('login');
                changed = true;
            }

            if (params.get('forbidden')) {
                var toast = document.createElement('div');
                toast.className = 'fixed top-4 left-1/2 transform -translate-x-1/2 bg-red-600 text-white px-4 py-2 rounded z-50';
                toast.textContent = 'Access denied: you do not have permission to view that page.';
                document.body.appendChild(toast);
                setTimeout(function () { toast.remove(); }, 5000);
                params.delete('forbidden');
                changed = true;
            }

            if (changed) {
                var qs = params.toString();
                history.replaceState(null, '', url.pathname + (qs ? '?' + qs : '') + url.hash);
            }
        }

        // Password show/hide toggles
        document.querySelectorAll('.toggle-pass').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var targetId = btn.getAttribute('data-target');
                var input = targetId ? document.getElementById(targetId) : null;
                if (!input) return;
                var isHidden = input.getAttribute('type') === 'password';
                input.setAttribute('type', isHidden ? 'text' : 'password');
                btn.textContent = isHidden ? 'Hide' : 'Show';
            });
        });

        // Client-side validation hint on register form
        var registerForm = document.getElementById('register-form');
        if (registerForm) {
            registerForm.addEventListener('submit', function (ev) {
                var emailInput = registerForm.querySelector('input[name="email"]');
                var emailValue = emailInput ? String(emailInput.value || '').trim() : '';
                if (emailValue !== '' && emailValue.indexOf('@') === -1) {
                    ev.preventDefault();
                    window.showAlertInModal('register-modal', 'Please enter a valid email address.', 'error');
                    return;
                }
                var passInput = registerForm.querySelector('input[name="password"]');
                var passValue = passInput ? String(passInput.value || '') : '';
                var valid = passValue.length >= 8 && /[A-Z]/.test(passValue) && /[a-z]/.test(passValue) && /[^A-Za-z0-9]/.test(passValue);
                if (passValue !== '' && !valid) {
                    ev.preventDefault();
                    window.showAlertInModal('register-modal', 'Password must be at least 8 chars and include 1 uppercase, 1 lowercase, and 1 symbol.', 'error');
                }
            });
        }

        // Cookie banner
        var cookieKey = 'learnmate_cookie_consent';
        var banner = document.getElementById('cookie-banner');
        var acceptBtn = document.getElementById('cookie-accept');
        var dismissBtn = document.getElementById('cookie-dismiss');
        if (banner && !localStorage.getItem(cookieKey)) {
            banner.classList.remove('hidden');
        }
        if (acceptBtn) {
            acceptBtn.addEventListener('click', function () {
                localStorage.setItem(cookieKey, 'accepted');
                if (banner) banner.classList.add('hidden');
            });
        }
        if (dismissBtn) {
            dismissBtn.addEventListener('click', function () {
                localStorage.setItem(cookieKey, 'dismissed');
                if (banner) banner.classList.add('hidden');
            });
        }

        // Mobile menu toggle
        var mobileToggle = document.getElementById('menu-toggle');
        var mobileMenuEl = document.getElementById('mobile-menu');
        if (mobileToggle && mobileMenuEl) {
            mobileToggle.addEventListener('click', function () {
                mobileMenuEl.classList.toggle('hidden');
            });
        }
    });
</script>
</body>

</html>
