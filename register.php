<?php
/**
 * RARL — Registration: Choose Type
 */
require_once __DIR__ . '/functions.php';
if (session_status() === PHP_SESSION_NONE) { session_name(MEMBER_SESSION_NAME); session_start(); }
if (!membershipEnabled()) renderMembershipPausedPageAndExit('Join');
if (!empty($_SESSION['member_id'])) redirect('dashboard.php');
echo htmlHead('Join the Community', false, ['description' => 'Become a member of the Robotics & Automation Research Lab (RARL), UK. Membership is free for researchers and research labs.']);
?>
<?= publicNav() ?>
<?php if (inviteActive()): ?>
<div class="bg-green-600 text-white text-sm text-center px-4 py-2.5"><i class="fa-solid fa-envelope-open-text"></i> You've been personally invited to join RARL. Welcome!</div>
<?php endif; ?>

<?php if (!canRegister()): ?>
<?= closedRegistrationHtml() ?>
<?php else: ?>
<section class="max-w-4xl mx-auto px-4 sm:px-6 pt-16 md:pt-20 pb-24">
    <h1 class="font-heading text-3xl md:text-4xl text-gray-900 dark:text-white">Who are you joining as?</h1>
    <p class="mt-4 text-lg text-gray-600 dark:text-gray-400 max-w-xl">Membership is free for one year. You can update your details later.</p>
    <div class="mt-10 grid md:grid-cols-2 gap-5">
      <a href="register-individual.php" class="group rarl-panel p-7 sm:p-8 flex flex-col hover:border-gray-400 dark:hover:border-gray-600">
        <h2 class="font-heading text-xl text-gray-900 dark:text-white">Individual researcher</h2>
        <p class="mt-2 text-gray-600 dark:text-gray-400">For students, researchers, professors and anyone working in or interested in robotics and automation.</p>
        <p class="mt-4 text-sm text-gray-500">We ask for your name, institution, country and research interests.</p>
        <span class="rarl-cta mt-7 self-start">Join as an individual</span>
      </a>
      <a href="register-lab.php" class="group rarl-panel p-7 sm:p-8 flex flex-col hover:border-gray-400 dark:hover:border-gray-600">
        <h2 class="font-heading text-xl text-gray-900 dark:text-white">Research lab</h2>
        <p class="mt-2 text-gray-600 dark:text-gray-400">For research groups, departments or university labs that want a shared presence and team certificates.</p>
        <p class="mt-4 text-sm text-gray-500">We ask for the lab name, university, principal investigator and research areas.</p>
        <span class="rarl-cta mt-7 self-start">Join as a lab</span>
      </a>
    </div>
    <p class="mt-10 text-sm text-gray-500 max-w-[60ch]">In return for the free year, members are expected to use the RARL affiliation as the second affiliation on at least one paper during that year.</p>
    <p class="mt-3 text-sm text-gray-500">Already a member? <a href="login.php" class="underline underline-offset-4 text-gray-700 dark:text-gray-300">Sign in</a></p>
</section>
<?php endif; ?>

<?= publicFooter() ?>
</body></html>
