<?php
/*
# Copyright (C) 2008 - 2026 Gerits Aurelien (Magix CMS).
# License GPLv3
*/

declare(strict_types=1);

namespace Plugins\Magixaccount\src;

use App\Frontend\Controller\BaseController;
use App\Component\Db\GlobalDataDb;
use Plugins\Magixaccount\db\MagixaccountFrontDb;
use Magepattern\Component\Tool\FormTool;
use Magepattern\Component\Tool\SmartyTool;
use Magepattern\Component\Tool\StringTool;
use Magepattern\Component\Tool\MailTool;
use Magepattern\Component\HTTP\Request;
use Magepattern\Component\HTTP\Session;
use Magepattern\Component\Security\CryptTool;

class FrontendController extends BaseController
{
    private const MIN_PASSWORD_LENGTH = 8;
    private const ALLOWED_SOCIAL_PROVIDERS = ['Google', 'LinkedIn'];

    private Session $sessionManager;
    private MagixaccountFrontDb $db;

    public function __construct()
    {
        parent::__construct();
        $this->sessionManager = new Session(true, 'magix_sess_id');
        $this->sessionManager->start();
        $this->db = new MagixaccountFrontDb();
    }

    public function run(): void
    {
        SmartyTool::addTemplateDir('front', ROOT_DIR . 'plugins' . DS . 'Magixaccount' . DS . 'views' . DS . 'front');

        $action = $_GET['action'] ?? 'login';

        // --- TRAITEMENT DES FORMULAIRES (POST) ---
        if ($action === 'login' && Request::isMethod('POST')) {
            $this->processLogin();
            return;
        }
        if ($action === 'register' && Request::isMethod('POST')) {
            $this->processRegister();
            return;
        }
        if ($action === 'update' && Request::isMethod('POST')) {
            $this->processUpdateProfile();
            return;
        }
        if ($action === 'forgot' && Request::isMethod('POST')) {
            $this->processForgot();
            return;
        }
        if ($action === 'reset' && Request::isMethod('POST')) {
            $this->processReset();
            return;
        }

        // --- AFFICHAGE DES VUES (GET) ---
        $allowedActions = ['login', 'register', 'profile', 'logout', 'forgot', 'reset', 'social_login', 'social_callback'];

        if (in_array($action, $allowedActions, true) && method_exists($this, $action)) {
            $this->$action();
        } else {
            $this->index();
        }
    }

    protected function redirect(string $url): void
    {
        if (!headers_sent()) {
            header('Location: ' . $url);
            exit;
        }

        $safeHtmlUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $safeJsUrl   = json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        echo '<script type="text/javascript">window.location.href=' . $safeJsUrl . ';</script>';
        echo '<noscript><meta http-equiv="refresh" content="0;url=' . $safeHtmlUrl . '" /></noscript>';
        exit;
    }

    /**
     * Valide qu'une URL de retour est strictement relative au site courant (anti Open-Redirect)
     */
    private function sanitizeReturnUrl(?string $rawUrl): string
    {
        $url = trim((string)$rawUrl);
        if ($url === '' || !str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return '';
        }
        if (preg_match('/[\r\n\\\\]/', $url)) {
            return '';
        }
        if (preg_match('#/magixaccount/(login|logout)(\?|$)#i', $url)) {
            return '';
        }

        return $url;
    }

    private function index(): void
    {
        $this->login();
    }

    private function login(): void
    {
        $safeRedirect = $this->sanitizeReturnUrl($_GET['redirect'] ?? '');
        if ($safeRedirect !== '') {
            $this->sessionManager->set('login_redirect', $safeRedirect);
        } else {
            $safeRedirect = $this->sanitizeReturnUrl((string)$this->sessionManager->get('login_redirect'));
        }

        if ($this->sessionManager->get('id_account')) {
            $target = $safeRedirect !== ''
                ? $safeRedirect
                : '/' . $this->currentLang['iso_lang'] . '/magixaccount/profile';
            $this->sessionManager->set('login_redirect', null);
            $this->redirect($target);
        }

        $this->view->caching = 0;
        $this->view->assign([
            'social_config'  => $this->db->getSocialConfig(),
            'login_expired'  => (($_GET['expired'] ?? '') === '1'),
            'login_error'    => FormTool::simpleClean((string)($_GET['error'] ?? '')),
            'login_redirect' => $safeRedirect
        ]);

        $this->view->display('login.tpl');
    }

    private function register(): void
    {
        if ($this->sessionManager->get('id_account')) {
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/profile');
        }

        $this->view->caching = 0;
        $this->view->display('register.tpl');
    }

    private function profile(): void
    {
        $idAccount = (int)$this->sessionManager->get('id_account');
        if ($idAccount <= 0) {
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login');
        }

        $userData = $this->db->getUserById($idAccount);
        if (empty($userData) || (int)($userData['is_active'] ?? 0) !== 1) {
            $this->sessionManager->destroy();
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login');
        }

        $this->view->caching = 0;
        $this->view->assign('user', $userData);
        $this->view->display('profile.tpl');
    }

    private function processLogin(): void
    {
        if (ob_get_length()) ob_clean();

        // 1. RATE LIMITING (Anti Brute-Force)
        $maxAttempts = 5;
        $lockoutTime = 300; // 5 minutes

        $attempts   = (int)$this->sessionManager->get('login_attempts');
        $lockoutEnd = (int)$this->sessionManager->get('login_lockout');

        if ($lockoutEnd > 0) {
            $remainingTime = $lockoutEnd - time();
            if ($remainingTime > 0) {
                $minutes = ceil($remainingTime / 60);
                $this->jsonResponse(false, "Trop de tentatives échouées. Veuillez patienter {$minutes} minute(s) avant de réessayer.");
            } else {
                $this->sessionManager->set('login_attempts', null);
                $this->sessionManager->set('login_lockout', null);
                $attempts = 0;
            }
        }

        $rawAccount = is_array($_POST['account'] ?? null) ? $_POST['account'] : [];
        $email      = strtolower(trim((string)FormTool::simpleClean((string)($rawAccount['email'] ?? ''))));
        $password   = (string)($rawAccount['password'] ?? '');

        if ($email === '' || $password === '') {
            $this->jsonResponse(false, 'Veuillez remplir tous les champs.');
        }

        $user = $this->db->getUserByEmail($email);

        // Vérification du mot de passe brut (avec repli sur la chaîne nettoyée pour compatibilité avec d'anciens comptes)
        $passwordMatches = false;
        if ($user && !empty($user['password_hash'])) {
            $hash = (string)$user['password_hash'];
            $passwordMatches = password_verify($password, $hash);
            if (!$passwordMatches) {
                $cleanedLegacy = (string)(FormTool::arrayClean(['password' => $password], 'content')['password'] ?? '');
                if ($cleanedLegacy !== '' && $cleanedLegacy !== $password) {
                    $passwordMatches = password_verify($cleanedLegacy, $hash);
                }
            }
        }

        if ($user && $passwordMatches) {
            $this->sessionManager->set('login_attempts', null);
            $this->sessionManager->set('login_lockout', null);

            if ((int)$user['is_active'] !== 1) {
                $this->jsonResponse(false, 'Ce compte a été désactivé ou est en attente de validation.');
            }

            $this->sessionManager->regenerate();
            $this->sessionManager->set('id_account', (int)$user['id_account']);
            $this->sessionManager->set('email', $user['email']);

            $postRedirect = $this->sanitizeReturnUrl((string)($_POST['redirect'] ?? ''));
            $sessRedirect = $this->sanitizeReturnUrl((string)$this->sessionManager->get('login_redirect'));
            $this->sessionManager->set('login_redirect', null);

            $redirectUrl = $postRedirect !== ''
                ? $postRedirect
                : ($sessRedirect !== '' ? $sessRedirect : '/' . $this->currentLang['iso_lang'] . '/magixaccount/profile');

            $this->jsonResponse(true, 'Connexion réussie', [
                'redirect' => $redirectUrl,
                'url'      => $redirectUrl
            ]);
        } else {
            $attempts++;
            $this->sessionManager->set('login_attempts', $attempts);

            if ($attempts >= $maxAttempts) {
                $this->sessionManager->set('login_lockout', time() + $lockoutTime);
                $this->jsonResponse(false, 'Trop de tentatives. Votre accès est bloqué pour 5 minutes.');
            }

            $remaining = $maxAttempts - $attempts;
            $this->jsonResponse(false, "Identifiants incorrects. Il vous reste {$remaining} tentative(s).");
        }
    }

    private function processRegister(): void
    {
        if (ob_get_length()) ob_clean();

        // 1. LE BOUCLIER HONEYPOT (Anti-bot basique)
        if (!empty($_POST['website_url'])) {
            $this->jsonResponse(true, 'Inscription réussie. Vous pouvez vous connecter.', ['type' => 'success']);
        }

        $rawAccount = is_array($_POST['account'] ?? null) ? $_POST['account'] : [];
        $form       = FormTool::arrayClean($rawAccount, 'content');
        $email      = strtolower(trim((string)($form['email'] ?? '')));
        $firstname  = trim((string)($form['firstname'] ?? ''));
        $lastname   = trim((string)($form['lastname'] ?? ''));
        $password   = (string)($rawAccount['password'] ?? '');

        if ($email === '' || $password === '' || $firstname === '') {
            $this->jsonResponse(false, 'Veuillez remplir les champs obligatoires.');
        }

        if (!StringTool::isMail($email)) {
            $this->jsonResponse(false, 'Adresse e-mail invalide.');
        }

        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $this->jsonResponse(false, 'Le mot de passe doit contenir au moins ' . self::MIN_PASSWORD_LENGTH . ' caractères.');
        }

        // 2. LE BOUCLIER GOOGLE RECAPTCHA v3
        $isHuman = true;
        if (class_exists('\Plugins\GoogleRecaptcha\src\FrontendController')) {
            $recaptcha = new \Plugins\GoogleRecaptcha\src\FrontendController();
            $isHuman = $recaptcha->verify('register');
        }

        if (!$isHuman) {
            $this->jsonResponse(false, 'La vérification de sécurité a échoué. Veuillez réessayer.');
        }

        // 3. VÉRIFICATION DE L'EXISTENCE DU COMPTE
        if (!empty($this->db->getUserByEmail($email))) {
            $this->jsonResponse(false, 'Cet e-mail est déjà utilisé.');
        }

        // 4. LECTURE DE LA CONFIGURATION POUR LE STATUT ACTIF
        $config = $this->db->getSocialConfig();
        $isManualValidation = (isset($config['manual_validation']) && (int)$config['manual_validation'] === 1);

        $data = [
            'email'         => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'firstname'     => $firstname,
            'lastname'      => $lastname,
            'is_active'     => $isManualValidation ? 0 : 1
        ];

        if ($this->db->createAccount($data)) {
            if ($isManualValidation) {
                $this->jsonResponse(true, 'Inscription enregistrée. Votre compte est en attente de validation par un administrateur.', ['type' => 'success']);
            } else {
                $this->jsonResponse(true, 'Inscription réussie. Vous pouvez vous connecter.', ['type' => 'success']);
            }
        } else {
            $this->jsonResponse(false, 'Erreur technique lors de l\'inscription.');
        }
    }

    private function processUpdateProfile(): void
    {
        if (ob_get_length()) ob_clean();

        $idAccount = (int)$this->sessionManager->get('id_account');
        if ($idAccount <= 0) {
            $this->jsonResponse(false, 'Session expirée.');
        }

        // 1. Récupération et nettoyage (mots de passe conservés bruts)
        $rawAccount  = is_array($_POST['account'] ?? null) ? $_POST['account'] : [];
        $accountForm = FormTool::arrayClean($rawAccount, 'content');
        $profileForm = FormTool::arrayClean($_POST['profile'] ?? [], 'content');

        // 2. Validation du nouvel e-mail et du prénom
        $newEmail  = strtolower(trim((string)($accountForm['email'] ?? '')));
        $firstname = trim((string)($accountForm['firstname'] ?? ''));
        $lastname  = trim((string)($accountForm['lastname'] ?? ''));

        if ($firstname === '') {
            $this->jsonResponse(false, 'Le prénom est obligatoire.');
        }

        if ($newEmail === '' || !StringTool::isMail($newEmail)) {
            $this->jsonResponse(false, 'Adresse e-mail invalide.');
        }

        if ($this->db->checkEmailExistsForOther($newEmail, $idAccount)) {
            $this->jsonResponse(false, 'Cette adresse e-mail est déjà utilisée par un autre compte.');
        }

        // 3. Validation et traitement du mot de passe (si renseigné)
        $newPasswordHash = null;
        $oldPassword     = (string)($rawAccount['old_password'] ?? '');
        $newPassword     = (string)($rawAccount['new_password'] ?? '');
        $confirmPassword = (string)($rawAccount['confirm_password'] ?? '');

        if ($newPassword !== '') {
            if (mb_strlen($newPassword) < self::MIN_PASSWORD_LENGTH) {
                $this->jsonResponse(false, 'Le nouveau mot de passe doit contenir au moins ' . self::MIN_PASSWORD_LENGTH . ' caractères.');
            }
            if ($newPassword !== $confirmPassword) {
                $this->jsonResponse(false, 'Les nouveaux mots de passe ne correspondent pas.');
            }

            $currentHash = $this->db->getPasswordHashById($idAccount);
            if ($currentHash !== '') {
                if ($oldPassword === '') {
                    $this->jsonResponse(false, 'Veuillez saisir votre mot de passe actuel pour en définir un nouveau.');
                }
                if (!password_verify($oldPassword, $currentHash)) {
                    $this->jsonResponse(false, 'Votre mot de passe actuel est incorrect.');
                }
            }

            $newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        }

        // 4. Préparation des données
        $accountData = [
            'email'     => $newEmail,
            'firstname' => $firstname,
            'lastname'  => $lastname
        ];

        $profileData = [
            'company' => isset($profileForm['company']) && trim((string)$profileForm['company']) !== '' ? trim((string)$profileForm['company']) : null,
            'phone'   => isset($profileForm['phone']) && trim((string)$profileForm['phone']) !== '' ? trim((string)$profileForm['phone']) : null
        ];

        // 5. Mise à jour de la base de données
        if ($this->db->updateProfile($idAccount, $accountData, $profileData, $newPasswordHash)) {
            $this->sessionManager->set('email', $newEmail);

            if ($newPasswordHash !== null) {
                $this->sessionManager->regenerate();
            }

            $this->jsonResponse(true, 'Profil mis à jour avec succès.', ['type' => 'update', 'reload' => true]);
        } else {
            $this->jsonResponse(false, 'Erreur lors de la mise à jour.');
        }
    }

    private function logout(): void
    {
        $this->sessionManager->destroy();
        $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login');
    }

    /**
     * Affiche le formulaire de demande de réinitialisation
     */
    private function forgot(): void
    {
        $this->view->caching = 0;
        $this->view->display('forgot.tpl');
    }

    /**
     * Traite la demande de réinitialisation et envoie l'e-mail
     */
    private function processForgot(): void
    {
        if (ob_get_length()) ob_clean();

        // 1. Honeypot anti-bot
        if (!empty($_POST['website_url'])) {
            $this->jsonResponse(true, 'Si votre adresse e-mail existe, un lien de réinitialisation vous a été envoyé.', ['type' => 'success']);
        }

        // 2. Rate limiting (max 3 demandes par fenêtre de 10 minutes en session)
        $windowStart = (int)$this->sessionManager->get('forgot_window_start');
        $forgotCount = (int)$this->sessionManager->get('forgot_attempts');
        $now         = time();

        if ($windowStart === 0 || ($now - $windowStart) > 600) {
            $windowStart = $now;
            $forgotCount = 0;
        }

        if ($forgotCount >= 3) {
            $this->jsonResponse(false, 'Trop de demandes effectuées. Veuillez patienter quelques minutes avant de réessayer.');
        }

        $form  = FormTool::arrayClean($_POST['account'] ?? [], 'content');
        $email = strtolower(trim((string)($form['email'] ?? '')));

        if ($email === '' || !StringTool::isMail($email)) {
            $this->jsonResponse(false, 'Adresse e-mail invalide.');
        }

        $this->sessionManager->set('forgot_window_start', $windowStart);
        $this->sessionManager->set('forgot_attempts', $forgotCount + 1);

        $user = $this->db->getUserByEmail($email);

        if (!empty($user) && (int)($user['is_active'] ?? 0) === 1) {
            $token     = bin2hex(random_bytes(32));
            $expiresAt = date('Y-m-d H:i:s', strtotime('+1 hour'));

            if (!$this->db->saveResetToken((int)$user['id_account'], $token, $expiresAt)) {
                $this->logger->log('Oubli MDP : échec d\'enregistrement du token en BDD pour id_account=' . (int)$user['id_account'], 'error');
            } else {
                $secureBaseUrl = $this->db->getSecureBaseUrl();
                $iso           = strtolower((string)($this->currentLang['iso_lang'] ?? 'fr'));
                $resetLink     = $secureBaseUrl . $iso . '/magixaccount/reset?token=' . $token;

                $isSmtp = isset($this->siteSettings['smtp_enabled']['value'])
                    && (string)$this->siteSettings['smtp_enabled']['value'] === '1';

                $encryption = strtolower(trim((string)($this->siteSettings['set_encryption']['value'] ?? '')));
                if (in_array($encryption, ['none', 'null', '0', 'false'], true)) {
                    $encryption = '';
                }

                $encryptedPassword = (string)($this->siteSettings['set_password']['value'] ?? '');
                $smtpPassword      = $encryptedPassword !== '' ? (string)CryptTool::decrypt($encryptedPassword) : '';

                $mailer = new MailTool($isSmtp ? 'smtp' : 'mail', [
                    'setHost'       => trim((string)($this->siteSettings['set_host']['value'] ?? '')),
                    'setPort'       => (int)($this->siteSettings['set_port']['value'] ?? 25),
                    'setEncryption' => $encryption,
                    'setUsername'   => trim((string)($this->siteSettings['set_username']['value'] ?? '')),
                    'setPassword'   => $smtpPassword,
                ]);

                $senderEmail = trim((string)($this->siteSettings['mail_sender']['value'] ?? ''));
                if ($senderEmail === '' || !StringTool::isMail($senderEmail)) {
                    $senderEmail = trim((string)($this->siteSettings['set_username']['value'] ?? ''));
                }

                $tplFile = ROOT_DIR . 'plugins' . DS . 'Magixaccount' . DS . 'views' . DS . 'front' . DS . 'emails' . DS . 'reset_password.tpl';

                if ($senderEmail === '' || !StringTool::isMail($senderEmail)) {
                    $this->logger->log('Oubli MDP : mail_sender et set_username absents ou invalides.', 'error');
                } elseif (!file_exists($tplFile)) {
                    $this->logger->log("Oubli MDP : template introuvable ({$tplFile}).", 'error');
                } else {
                    $emailContext = [
                        'companyData' => [],
                        'logos'       => ['header' => null, 'footer' => null]
                    ];
                    if (class_exists(GlobalDataDb::class)) {
                        $globalDb = new GlobalDataDb();
                        $emailContext = $globalDb->getEmailContextData();
                    }

                    $siteUrl     = rtrim($secureBaseUrl, '/');
                    $skinFolder  = (string)($this->siteSettings['theme']['value'] ?? 'default');
                    $companyName = trim((string)($this->siteSettings['company_name']['value'] ?? 'Service Web'));

                    // Protection RFC 2822 du nom affiché pour Symfony Mailer
                    $safeCompanyName = str_replace(['"', "\r", "\n"], '', $companyName);
                    $fromHeader = $safeCompanyName !== ''
                        ? '"' . $safeCompanyName . '" <' . $senderEmail . '>'
                        : $senderEmail;

                    $recipientName = trim((string)($user['firstname'] ?? '') . ' ' . (string)($user['lastname'] ?? ''));
                    if ($recipientName === '') {
                        $recipientName = (string)$user['email'];
                    }

                    $emailData = [
                        'user'        => $user,
                        'reset_link'  => $resetLink,
                        'site_url'    => $siteUrl,
                        'skin_url'    => $siteUrl . '/skin/' . $skinFolder,
                        'base_url'    => $secureBaseUrl,
                        'companyData' => $emailContext['companyData'] ?? [],
                        'logo'        => $emailContext['logos']['header'] ?? null,
                        'logoFooter'  => $emailContext['logos']['footer'] ?? null,
                    ];

                    try {
                        $sent = $mailer->sendTemplate(
                            'front',
                            'emails/reset_password.tpl',
                            $emailData,
                            'Réinitialisation de votre mot de passe',
                            $fromHeader,
                            [(string)$user['email'] => $recipientName],
                            [],
                            $senderEmail
                        );

                        if ($sent === false) {
                            $this->logger->log(
                                sprintf(
                                    'Oubli MDP : MailTool::sendTemplate() a retourné false (mode=%s, host=%s, port=%d, enc=%s, from=%s, to=%s)',
                                    $isSmtp ? 'smtp' : 'mail',
                                    (string)($this->siteSettings['set_host']['value'] ?? ''),
                                    (int)($this->siteSettings['set_port']['value'] ?? 25),
                                    $encryption !== '' ? $encryption : 'none',
                                    $senderEmail,
                                    (string)$user['email']
                                ),
                                'error'
                            );
                        }
                    } catch (\Throwable $e) {
                        $this->logger->log('Erreur SMTP Oubli MDP : ' . $e->getMessage(), 'error');
                    }
                }
            }
        }

        // IMPORTANT : On affiche un succès même si l'email n'existe pas (Sécurité anti-énumération)
        $this->jsonResponse(true, 'Si votre adresse e-mail existe, un lien de réinitialisation vous a été envoyé.', ['type' => 'success']);
    }

    /**
     * Affiche le formulaire pour saisir un nouveau mot de passe
     */
    private function reset(): void
    {
        $token     = trim((string)($_GET['token'] ?? ''));
        $idAccount = $this->db->verifyResetToken($token);

        if (!$idAccount) {
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login?error=token_invalid');
        }

        $this->view->caching = 0;
        $this->view->assign('reset_token', $token);
        $this->view->display('reset.tpl');
    }

    /**
     * Traite la sauvegarde du nouveau mot de passe
     */
    private function processReset(): void
    {
        if (ob_get_length()) ob_clean();

        $token      = trim((string)($_POST['token'] ?? ''));
        $rawAccount = is_array($_POST['account'] ?? null) ? $_POST['account'] : [];
        $password   = (string)($rawAccount['password'] ?? '');
        $confirm    = (string)($rawAccount['password_confirm'] ?? '');

        if ($password === '' || $confirm === '') {
            $this->jsonResponse(false, 'Veuillez remplir tous les champs.');
        }

        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $this->jsonResponse(false, 'Le mot de passe doit contenir au moins ' . self::MIN_PASSWORD_LENGTH . ' caractères.');
        }

        if ($password !== $confirm) {
            $this->jsonResponse(false, 'Les mots de passe ne correspondent pas.');
        }

        $idAccount = $this->db->verifyResetToken($token);

        if (!$idAccount) {
            $this->jsonResponse(false, 'Le lien de réinitialisation est invalide ou a expiré.');
        }

        $newHash = password_hash($password, PASSWORD_DEFAULT);

        if ($this->db->updatePassword($idAccount, $newHash)) {
            $redirectUrl = '/' . $this->currentLang['iso_lang'] . '/magixaccount/login';
            $this->jsonResponse(true, 'Votre mot de passe a été modifié avec succès. Vous pouvez vous connecter.', [
                'redirect' => $redirectUrl,
                'url'      => $redirectUrl
            ]);
        } else {
            $this->jsonResponse(false, 'Une erreur technique est survenue.');
        }
    }

    /**
     * Résout le chemin Composer autoload d'Hybridauth
     */
    private function loadHybridauthAutoload(): void
    {
        $candidates = [
            ROOT_DIR . 'plugins' . DS . 'Magixaccount' . DS . 'vendor' . DS . 'autoload.php',
            ROOT_DIR . 'plugins' . DS . 'Magixaccount' . DS . 'vendors' . DS . 'vendor' . DS . 'autoload.php',
        ];

        foreach ($candidates as $path) {
            if (file_exists($path)) {
                require_once $path;
                return;
            }
        }

        throw new \Exception("Librairie Hybridauth manquante. Avez-vous lancé 'composer require hybridauth/hybridauth' ?");
    }

    /**
     * Initialise la configuration Hybridauth
     */
    private function getHybridauthConfig(): array
    {
        $dbConfig = $this->db->getSocialConfig();
        $baseUrl  = rtrim((string)$this->view->getTemplateVars('site_url'), '/');
        $iso      = $this->currentLang['iso_lang'] ?? 'fr';

        return [
            'callback' => $baseUrl . '/' . $iso . '/magixaccount/social_callback',
            'providers' => [
                'Google' => [
                    'enabled' => !empty($dbConfig['google_enabled']),
                    'keys'    => [
                        'id'     => $dbConfig['google_client_id'] ?? '',
                        'secret' => $dbConfig['google_client_secret'] ?? ''
                    ],
                ],
                'LinkedIn' => [
                    'enabled' => !empty($dbConfig['linkedin_enabled']),
                    'keys'    => [
                        'id'     => $dbConfig['linkedin_client_id'] ?? '',
                        'secret' => $dbConfig['linkedin_client_secret'] ?? ''
                    ],
                ]
            ]
        ];
    }

    /**
     * Redirige l'utilisateur vers Google ou LinkedIn
     */
    private function social_login(): void
    {
        $provider = (string)($_GET['provider'] ?? '');

        if (!in_array($provider, self::ALLOWED_SOCIAL_PROVIDERS, true)) {
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login');
        }

        try {
            $this->loadHybridauthAutoload();
            $this->sessionManager->set('social_provider', $provider);

            $config     = $this->getHybridauthConfig();
            $hybridauth = new \Hybridauth\Hybridauth($config);

            $hybridauth->authenticate($provider);

            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/social_callback?provider=' . rawurlencode($provider));
        } catch (\Throwable $e) {
            $this->logger->log('Erreur Social Login Init: ' . $e->getMessage(), 'error');
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login?error=social_init');
        }
    }

    /**
     * Route de retour depuis Google/LinkedIn
     */
    private function social_callback(): void
    {
        $provider = (string)($_GET['provider'] ?? '');
        if ($provider === '') {
            $provider = (string)$this->sessionManager->get('social_provider');
        }
        $this->sessionManager->set('social_provider', null);

        if (!in_array($provider, self::ALLOWED_SOCIAL_PROVIDERS, true)) {
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login');
        }

        try {
            $this->loadHybridauthAutoload();

            $config      = $this->getHybridauthConfig();
            $hybridauth  = new \Hybridauth\Hybridauth($config);
            $adapter     = $hybridauth->authenticate($provider);
            $userProfile = $adapter->getUserProfile();

            $adapter->disconnect();

            $providerUid   = (string)($userProfile->identifier ?? '');
            $email         = strtolower(trim((string)($userProfile->email ?? '')));
            $firstName     = trim((string)($userProfile->firstName ?? ''));
            $lastName      = trim((string)($userProfile->lastName ?? ''));
            $emailVerified = $userProfile->emailVerified ?? false;

            if ($email === '') {
                throw new \Exception("L'e-mail est requis mais non fourni par le réseau social.");
            }

            if ($emailVerified !== true && $emailVerified !== 'true' && $emailVerified !== 1) {
                $this->logger->log("Tentative de connexion sociale bloquée : L'adresse e-mail ({$email}) n'est pas vérifiée chez le fournisseur ({$provider}).", 'security');
                $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login?error=email_not_verified');
            }

            if ($providerUid === '') {
                throw new \Exception("L'identifiant unique du réseau social est introuvable.");
            }

            // 1. L'utilisateur a-t-il déjà connecté ce réseau social ?
            $user = $this->db->getUserBySocialProvider($provider, $providerUid);
            $isManualValidation = false;

            if (!$user) {
                // 2. L'email existe-t-il déjà pour un compte classique ?
                $user = $this->db->getUserByEmail($email);

                if ($user) {
                    $this->db->linkSocialAccount((int)$user['id_account'], $provider, $providerUid);
                } else {
                    // 3. Nouveau visiteur -> Création d'un compte à la volée
                    $dbConfig           = $this->db->getSocialConfig();
                    $isManualValidation = (isset($dbConfig['manual_validation']) && (int)$dbConfig['manual_validation'] === 1);

                    $newAccountData = [
                        'email'         => $email,
                        'password_hash' => null,
                        'firstname'     => $firstName,
                        'lastname'      => $lastName,
                        'is_active'     => $isManualValidation ? 0 : 1
                    ];

                    if ($this->db->createAccount($newAccountData)) {
                        $user = $this->db->getUserByEmail($email);
                        $this->db->linkSocialAccount((int)$user['id_account'], $provider, $providerUid);
                    } else {
                        throw new \Exception('Impossible de créer le compte Magix.');
                    }
                }
            }

            // 4. Connexion du client via le système Magix
            if ((int)$user['is_active'] === 0) {
                $errorType = $isManualValidation ? 'account_pending' : 'account_disabled';
                $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login?error=' . $errorType);
            }

            $this->sessionManager->regenerate();
            $this->sessionManager->set('id_account', (int)$user['id_account']);
            $this->sessionManager->set('email', $user['email']);

            $sessRedirect = $this->sanitizeReturnUrl((string)$this->sessionManager->get('login_redirect'));
            $this->sessionManager->set('login_redirect', null);

            $target = $sessRedirect !== ''
                ? $sessRedirect
                : '/' . $this->currentLang['iso_lang'] . '/magixaccount/profile';

            $this->redirect($target);
        } catch (\Throwable $e) {
            $this->logger->log("Erreur Social Callback ({$provider}): " . $e->getMessage(), 'error');
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login?error=social_failed');
        }
    }
}
