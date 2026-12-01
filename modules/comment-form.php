<?php if (!defined('__TYPECHO_ROOT_DIR__')) exit;
require_once __DIR__ . '/comment-util.php';
$_cOptions = $this->options;
$_cUser = $this->user;
$_cLogin = $_cUser->hasLogin();
$_cRequireLogin = !empty($_cOptions->commentsRequireLogin);
$_cGhBtn = comment_github_button($_cOptions, $this->permalink);
$_cGhUrl = comment_github_url($_cOptions, $this->permalink);
$_cAuthor = \Typecho\Cookie::get('__typecho_remember_author', '');
$_cMail = \Typecho\Cookie::get('__typecho_remember_mail', '');
$_cUrl = \Typecho\Cookie::get('__typecho_remember_url', '');
?>
<?php if (!$_cLogin && $_cRequireLogin): ?>
<div class="comma-login-required">
  <svg class="comma-login-required-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5Z"/></svg>
  <p class="comma-login-required-text"><?php echo __t($_cGhUrl !== '' ? 'comments.loginRequired' : 'comments.loginRequiredGeneric'); ?></p>
  <?php if ($_cGhUrl !== ''): ?>
  <a class="comma-login-required-btn" href="<?php echo htmlspecialchars($_cGhUrl); ?>">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
    <span><?php echo __t('comments.loginWithGithub'); ?></span>
  </a>
  <?php endif; ?>
</div>
<?php else: ?>
<form class="comma-form" id="comma-form">
  <input type="hidden" name="parent" value="0">

  <?php if ($_cLogin): ?>
  <!-- 已登录 -->
  <div class="comma-identity-box">
    <img class="comma-identity-avatar" src="<?php echo htmlspecialchars(comment_avatar($_cUser->mail, '', $_cUser->screenName)); ?>" alt="" width="28" height="28" onerror="this.onerror=null;this.src=this.dataset.fallback" data-fallback="<?php echo htmlspecialchars(comment_letter_avatar($_cUser->screenName)); ?>">
    <span class="comma-identity-name"><?php echo htmlspecialchars($_cUser->screenName); ?></span>
  </div>
  <?php else: ?>

  <!-- 游客 -->
  <div class="comma-identity-box" data-guest hidden>
    <img class="comma-identity-avatar" src="" alt="" width="28" height="28">
    <span class="comma-identity-name"></span>
  </div>
  <?php endif; ?>

  <textarea id="comma-text" name="text" rows="4" maxlength="3000" required
            class="comma-textarea" placeholder="<?php echo __t('comments.contentPlaceholder'); ?>"></textarea>
  <div class="comma-toolbar">
    <span class="comma-hint"><?php echo __t('comments.mdHint'); ?></span>
    <span class="comma-count">0/3000</span>
  </div>

  <?php if (!$_cLogin): ?>
  <div class="comma-fields">
    <input type="text" id="comma-author" name="author" maxlength="150" required
           class="comma-input" value="<?php echo htmlspecialchars($_cAuthor); ?>" placeholder="<?php echo __t('comments.name'); ?>">
    <input type="email" id="comma-mail" name="mail" maxlength="150" required
           class="comma-input" value="<?php echo htmlspecialchars($_cMail); ?>" placeholder="<?php echo __t('comments.mail'); ?>">
    <input type="url" id="comma-url" name="url" maxlength="255"
           class="comma-input" value="<?php echo htmlspecialchars($_cUrl); ?>" placeholder="<?php echo __t('comments.url'); ?>">
  </div>
  <?php endif; ?>

  <div class="comma-bottom">
    <?php if (!$_cLogin && $_cGhBtn !== ''): ?>
      <?php echo $_cGhBtn; ?>
    <?php endif; ?>
    <span class="comma-spacer"></span>
    <button type="submit" class="comma-submit-btn"><?php echo __t('comments.submit'); ?></button>
  </div>
</form>
<?php endif; ?>
