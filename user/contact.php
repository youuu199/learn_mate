<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$isLoggedIn = !empty($_SESSION['user']);
$userName = (string)($_SESSION['user']['name'] ?? '');
$userEmail = (string)($_SESSION['user']['email'] ?? '');
$userId = isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : 0;

$subjectOptions = [
    'general' => 'General Question',
    'course_inquiry' => 'Course Inquiry',
    'technical_support' => 'Technical Support',
    'billing' => 'Payment / Enrollment',
    'other' => 'Other',
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!$isLoggedIn || $userId <= 0) {
        redirect_to($basePath . '/?login=required');
    }

    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Session expired. Please try again.');
        redirect_to($basePath . '/user/contact.php');
    }

    $subject = trim((string)($_POST['subject'] ?? ''));
    $phone = trim((string)($_POST['phone'] ?? ''));
    $message = trim((string)($_POST['message'] ?? ''));

    if (!array_key_exists($subject, $subjectOptions)) {
        set_flash('error', 'Please select a valid subject.');
        redirect_to($basePath . '/user/contact.php');
    }
    if ($userName === '' || !filter_var($userEmail, FILTER_VALIDATE_EMAIL) || $message === '') {
        set_flash('error', 'Please fill in all required fields.');
        redirect_to($basePath . '/user/contact.php');
    }
    if (mb_strlen($phone) > 20) {
        set_flash('error', 'Phone number must be 20 characters or fewer.');
        redirect_to($basePath . '/user/contact.php');
    }
    if (mb_strlen($message) > 255) {
        set_flash('error', 'Message must be 255 characters or fewer.');
        redirect_to($basePath . '/user/contact.php');
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO contact (user_id, contact_name, contact_email, contact_phone, subject, message)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $userName, $userEmail, $phone === '' ? null : $phone, $subject, $message]);
        set_flash('success', 'Message sent. We will get back to you soon.');
    } catch (PDOException $ex) {
        error_log('Contact insert failed: ' . $ex->getMessage());
        set_flash('error', 'Could not send your message right now.');
    }

    redirect_to($basePath . '/user/contact.php');
}

include __DIR__ . '/header.php';
?>

<!-- Hero -->
<section class="bg-gradient-to-r from-indigo-600 via-purple-600 to-pink-600 text-white text-center py-20 px-6">
    <h1 class="text-4xl md:text-5xl font-bold mb-4">Get in Touch with Learn Mate</h1>
    <p class="text-lg text-gray-100 max-w-2xl mx-auto">
        We'd love to hear from you. Questions, suggestions, or support &mdash; our team is ready to help.
    </p>
</section>

<!-- Contact Form & Info -->
<section class="py-20 px-6">
    <div class="max-w-6xl mx-auto grid gap-12 lg:grid-cols-2">
        <div class="bg-white rounded-2xl shadow-lg p-8">
            <h2 class="text-2xl font-bold mb-6 text-gray-800">Send Us a Message</h2>
            <?php if (!$isLoggedIn): ?>
                <div class="mb-4 px-4 py-3 rounded text-sm bg-yellow-100 text-yellow-800">
                    Please log in to send us a message.
                </div>
            <?php endif; ?>
            <form action="<?php echo e($basePath . '/user/contact.php'); ?>" method="POST" class="space-y-4">
                <?php echo csrf_field(); ?>
                <div>
                    <label class="block mb-1 font-medium text-gray-700" for="name">Full Name</label>
                    <input type="text" id="name" value="<?php echo e($userName); ?>" <?php echo $isLoggedIn ? 'readonly' : 'disabled'; ?>
                        class="w-full px-4 py-2 border rounded-xl bg-gray-50 cursor-not-allowed" placeholder="Your Name">
                </div>
                <div>
                    <label class="block mb-1 font-medium text-gray-700" for="email">Email Address</label>
                    <input type="email" id="email" value="<?php echo e($userEmail); ?>" <?php echo $isLoggedIn ? 'readonly' : 'disabled'; ?>
                        class="w-full px-4 py-2 border rounded-xl bg-gray-50 cursor-not-allowed" placeholder="you@example.com">
                </div>
                <div>
                    <label class="block mb-1 font-medium text-gray-700" for="phone">Phone (optional)</label>
                    <input type="text" id="phone" name="phone" maxlength="20" <?php echo $isLoggedIn ? '' : 'disabled'; ?>
                        class="w-full px-4 py-2 border rounded-xl focus:outline-none focus:ring-2 focus:ring-indigo-500 <?php echo $isLoggedIn ? '' : 'bg-gray-100 cursor-not-allowed'; ?>"
                        placeholder="+95 9...">
                </div>
                <div>
                    <label class="block mb-1 font-medium text-gray-700" for="subject">Subject</label>
                    <select id="subject" name="subject" required <?php echo $isLoggedIn ? '' : 'disabled'; ?>
                        class="w-full px-4 py-2 border rounded-xl focus:outline-none focus:ring-2 focus:ring-indigo-500 <?php echo $isLoggedIn ? '' : 'bg-gray-100 cursor-not-allowed'; ?>">
                        <option value="">Select a subject</option>
                        <?php foreach ($subjectOptions as $val => $label): ?>
                            <option value="<?php echo e($val); ?>"><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block mb-1 font-medium text-gray-700" for="message">Message (max 255 characters)</label>
                    <textarea id="message" name="message" rows="5" maxlength="255" required <?php echo $isLoggedIn ? '' : 'disabled'; ?>
                        class="w-full px-4 py-2 border rounded-xl focus:outline-none focus:ring-2 focus:ring-indigo-500 <?php echo $isLoggedIn ? '' : 'bg-gray-100 cursor-not-allowed'; ?>"
                        placeholder="Write your message..."></textarea>
                </div>
                <button type="submit" <?php echo $isLoggedIn ? '' : 'disabled'; ?>
                    class="bg-indigo-600 text-white px-6 py-3 rounded-xl font-semibold hover:bg-indigo-700 transition w-full <?php echo $isLoggedIn ? '' : 'opacity-60 cursor-not-allowed'; ?>">
                    Send Message
                </button>
            </form>
        </div>

        <div class="space-y-6">
            <div class="bg-white rounded-2xl shadow-lg p-8">
                <h2 class="text-2xl font-bold mb-4 text-gray-800">Contact Information</h2>
                <p class="mb-2"><strong>Email:</strong> <a href="mailto:support@learnmate.com" class="text-indigo-600 hover:underline">support@learnmate.com</a></p>
                <p class="mb-2"><strong>Phone:</strong> <a href="tel:+959755675789" class="text-indigo-600 hover:underline">+959755675789</a></p>
                <p class="mb-2"><strong>Address:</strong> 123 Learn Mate St, Yangon, Myanmar</p>
            </div>

            <div class="bg-white rounded-2xl shadow-lg overflow-hidden h-64">
                <iframe class="w-full h-full"
                    src="https://maps.google.com/maps?q=Yangon%2C%20Myanmar&t=&z=12&ie=UTF8&iwloc=&output=embed"
                    frameborder="0" allowfullscreen loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
            </div>
        </div>
    </div>
</section>

<!-- CTA -->
<section class="bg-indigo-700 text-white text-center py-16 px-6">
    <h2 class="text-3xl font-bold mb-4">Ready to Start Learning?</h2>
    <p class="mb-6 text-gray-200">Join thousands of learners already mastering new skills on Learn Mate.</p>
    <a href="<?php echo e($basePath . '/?register=open'); ?>"
        class="bg-white text-indigo-700 px-8 py-3 rounded-xl font-semibold hover:bg-gray-100 transition inline-block">
        Get Started Free
    </a>
</section>

<?php include __DIR__ . '/footer.php'; ?>
