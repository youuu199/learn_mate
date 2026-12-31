<?php
if (!defined('LM_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
    </div> <!-- /layout -->
    <script>
        (function () {
            document.querySelectorAll('[data-flash]').forEach(function (el) {
                setTimeout(function () {
                    el.style.opacity = '0';
                    setTimeout(function () { el.style.display = 'none'; }, 300);
                }, 3500);
            });
        })();
    </script>
</body>
</html>
