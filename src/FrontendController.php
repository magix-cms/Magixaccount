<?php
/*
# Copyright (C) 2008 - 2026 Gerits Aurelien (Magix CMS).
# License GPLv3
*/

declare(strict_types=1);

namespace Plugins\Magixaccount\src;

use App\Frontend\Controller\BaseController;
use Plugins\Magixaccount\db\MagixaccountFrontDb;
use Magepattern\Component\Tool\FormTool;
use Magepattern\Component\Tool\SmartyTool;
use Magepattern\Component\Tool\StringTool;
use Magepattern\Component\Tool\MailTool;
use Magepattern\Component\HTTP\Request;
use Magepattern\Component\HTTP\Session;

class FrontendController extends BaseController
{
    private Session $sessionManager;
    private MagixaccountFrontDb $db;

    public function __construct()
    {
        parent::__construct();
        // Utilisation de la librairie Session de Magepattern[cite: 21]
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
        // NOUVEAU : Traitement de l'oubli de mot de passe
        if ($action === 'forgot' && Request::isMethod('POST')) {
            $this->processForgot();
            return;
        }
        // NOUVEAU : Traitement du nouveau mot de passe
        if ($action === 'reset' && Request::isMethod('POST')) {
            $this->processReset();
            return;
        }

        // --- AFFICHAGE DES VUES (GET) ---
        // NOUVEAU : Ajout de 'forgot' et 'reset' à la liste blanche
        $allowedActions = ['login', 'register', 'profile', 'logout', 'forgot', 'reset', 'social_login', 'social_callback'];

        if (in_array($action, $allowedActions) && method_exists($this, $action)) {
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

        echo '<script type="text/javascript">window.location.href="' . $url . '";</script>';
        echo '<noscript><meta http-equiv="refresh" content="0;url=' . $url . '" /></noscript>';
        exit;
    }

    private function index(): void
    {
        $this->login(); // Mise à jour de l'appel
    }


    private function login(): void
    {
        if ($this->sessionManager->get('id_account')) {
            $this->redirect('/'.$this->currentLang['iso_lang'].'/magixaccount/profile');
        }

        // NOUVEAU : On injecte la configuration pour afficher (ou non) les boutons
        $this->view->assign('social_config', $this->db->getSocialConfig());

        $this->view->display('login.tpl');
    }


    private function register(): void
    {
        $this->view->display('register.tpl');
    }

    private function profile(): void
    {
        $idAccount = (int)$this->sessionManager->get('id_account');
        if (!$idAccount) {
            // CORRECTION : Ajout de la langue dans l'URL de redirection
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login');
        }

        $userData = $this->db->getUserById($idAccount);
        $myOrders = $this->db->getLinkedData('mc_shop_order', 'id_account', $idAccount);

        $this->view->assign([
            'user'   => $userData,
            'orders' => $myOrders
        ]);

        $this->view->display('profile.tpl');
    }

    private function processLogin(): void
    {
        if (ob_get_length()) ob_clean();

        // 1. RATE LIMITING (Anti Brute-Force)
        $maxAttempts = 5; // Nombre maximal d'essais
        $lockoutTime = 300; // Temps de blocage en secondes (5 minutes)

        $attempts = (int)$this->sessionManager->get('login_attempts');
        $lockoutEnd = (int)$this->sessionManager->get('login_lockout');

        if ($lockoutEnd > 0) {
            $remainingTime = $lockoutEnd - time();
            if ($remainingTime > 0) {
                $minutes = ceil($remainingTime / 60);
                $this->jsonResponse(false, "Trop de tentatives échouées. Veuillez patienter {$minutes} minute(s) avant de réessayer.");
            } else {
                // Le temps de blocage est écoulé, on réinitialise (utilisation de set(null) au lieu de remove())
                $this->sessionManager->set('login_attempts', null);
                $this->sessionManager->set('login_lockout', null);
                $attempts = 0;
            }
        }

        $form = FormTool::arrayClean($_POST['account'] ?? [], 'content');

        if (empty($form['email']) || empty($form['password'])) {
            $this->jsonResponse(false, 'Veuillez remplir tous les champs.');
        }

        $user = $this->db->getUserByEmail((string)$form['email']);

        if ($user && password_verify((string)$form['password'], $user['password_hash'])) {

            // Connexion réussie : on réinitialise les compteurs d'erreurs (utilisation de set(null))
            $this->sessionManager->set('login_attempts', null);
            $this->sessionManager->set('login_lockout', null);

            if ((int)$user['is_active'] !== 1) {
                $this->jsonResponse(false, 'Ce compte a été désactivé.');
            }

            $this->sessionManager->regenerate();
            $this->sessionManager->set('id_account', (int)$user['id_account']);
            $this->sessionManager->set('email', $user['email']);

            $redirectUrl = '/' . $this->currentLang['iso_lang'] . '/magixaccount/profile';
            $this->jsonResponse(true, 'Connexion réussie', [
                'redirect' => $redirectUrl,
                'url'      => $redirectUrl
            ]);
        } else {
            // Échec de la connexion : on incrémente le compteur
            $attempts++;
            $this->sessionManager->set('login_attempts', $attempts);

            if ($attempts >= $maxAttempts) {
                $this->sessionManager->set('login_lockout', time() + $lockoutTime);
                $this->jsonResponse(false, "Trop de tentatives. Votre accès est bloqué pour 5 minutes.");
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

        $form = FormTool::arrayClean($_POST['account'] ?? [], 'content');

        if (empty($form['email']) || empty($form['password']) || empty($form['firstname'])) {
            $this->jsonResponse(false, 'Veuillez remplir les champs obligatoires.');
        }

        if (!StringTool::isMail((string)$form['email'])) {
            $this->jsonResponse(false, 'Adresse e-mail invalide.');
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
        if (!empty($this->db->getUserByEmail((string)$form['email']))) {
            $this->jsonResponse(false, 'Cet e-mail est déjà utilisé.');
        }

        // 4. LECTURE DE LA CONFIGURATION POUR LE STATUT ACTIF
        $config = $this->db->getSocialConfig(); // Cette méthode retourne tout (mc_magixaccount_config), pas que le social !
        $isManualValidation = (isset($config['manual_validation']) && (int)$config['manual_validation'] === 1);

        $data = [
            'email'         => $form['email'],
            'password_hash' => password_hash($form['password'], PASSWORD_DEFAULT),
            'firstname'     => $form['firstname'],
            'lastname'      => $form['lastname'] ?? '',
            // Si la validation manuelle est activée, on crée inactif (0). Sinon actif (1).
            'is_active'     => $isManualValidation ? 0 : 1
        ];

        if ($this->db->createAccount($data)) {
            // On adapte le message de retour en fonction du type de validation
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
        if (!$idAccount) {
            $this->jsonResponse(false, 'Session expirée.');
        }

        // 1. Récupération et nettoyage
        $accountForm = FormTool::arrayClean($_POST['account'] ?? [], 'content');
        $profileForm = FormTool::arrayClean($_POST['profile'] ?? [], 'content');

        // 2. Validation du nouvel e-mail
        $newEmail = (string)($accountForm['email'] ?? '');
        if (empty($newEmail) || !StringTool::isMail($newEmail)) {
            $this->jsonResponse(false, 'Adresse e-mail invalide.');
        }

        if ($this->db->checkEmailExistsForOther($newEmail, $idAccount)) {
            $this->jsonResponse(false, 'Cette adresse e-mail est déjà utilisée par un autre compte.');
        }

        // 3. Validation et traitement du mot de passe (si l'utilisateur veut le changer)
        $newPasswordHash = null;
        if (!empty($accountForm['new_password'])) {
            if (empty($accountForm['old_password'])) {
                $this->jsonResponse(false, 'Veuillez saisir votre mot de passe actuel pour en définir un nouveau.');
            }
            if ($accountForm['new_password'] !== ($accountForm['confirm_password'] ?? '')) {
                $this->jsonResponse(false, 'Les nouveaux mots de passe ne correspondent pas.');
            }

            // Vérification de sécurité avec l'ancien mot de passe
            $currentHash = $this->db->getPasswordHashById($idAccount);
            if (!password_verify((string)$accountForm['old_password'], $currentHash)) {
                $this->jsonResponse(false, 'Votre mot de passe actuel est incorrect.');
            }

            $newPasswordHash = password_hash($accountForm['new_password'], PASSWORD_DEFAULT);
        }

        // 4. Préparation des données
        $accountData = [
            'email'     => $newEmail,
            'firstname' => $accountForm['firstname'] ?? '',
            'lastname'  => $accountForm['lastname'] ?? ''
        ];

        $profileData = [
            'company' => $profileForm['company'] ?? null,
            'phone'   => $profileForm['phone'] ?? null
        ];

        // 5. Mise à jour de la base de données
        if ($this->db->updateProfile($idAccount, $accountData, $profileData, $newPasswordHash)) {

            // Synchronisation de la session
            $this->sessionManager->set('email', $newEmail);

            if ($newPasswordHash !== null) {
                // Régénération de l'ID de session pour prévenir le vol de session après un changement critique
                $this->sessionManager->regenerate();
            }

            // L'instruction reload=true demande au Javascript de recharger la page proprement
            $this->jsonResponse(true, 'Profil mis à jour avec succès.', ['type' => 'update', 'reload' => true]);
        } else {
            $this->jsonResponse(false, 'Erreur lors de la mise à jour.');
        }
    }

    private function logout(): void
    {
        $this->sessionManager->destroy();
        // CORRECTION : Ajout de la langue dans l'URL de redirection
        $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login');
    }

    /**
     * Affiche le formulaire de demande de réinitialisation
     */
    private function forgot(): void
    {
        $this->view->display('forgot.tpl');
    }

    /**
     * Traite la demande de réinitialisation et envoie l'e-mail
     */
    private function processForgot(): void
    {
        if (ob_get_length()) ob_clean();

        $form = FormTool::arrayClean($_POST['account'] ?? [], 'content');

        if (empty($form['email']) || !StringTool::isMail((string)$form['email'])) {
            $this->jsonResponse(false, 'Adresse e-mail invalide.');
        }

        $user = $this->db->getUserByEmail((string)$form['email']);

        if (!empty($user)) {
            // 1. Génération d'un token sécurisé
            $token = bin2hex(random_bytes(32)); // Jeton de 64 caractères
            $expiresAt = date('Y-m-d H:i:s', strtotime('+1 hour')); // Valide 1 heure

            // 2. Enregistrement en base de données
            $this->db->saveResetToken((int)$user['id_account'], $token, $expiresAt);

            // 3. Préparation et envoi de l'e-mail
            // CORRECTION DE SÉCURITÉ : On utilise le domaine sécurisé en base pour prévenir l'ATO
            $secureBaseUrl = $this->db->getSecureBaseUrl();
            $resetLink = $secureBaseUrl . $this->currentLang['iso_lang'] . '/magixaccount/reset?token=' . $token;

            $isSmtp = isset($this->siteSettings['smtp_enabled']['value']) && $this->siteSettings['smtp_enabled']['value'] == '1';
            $mailer = new MailTool($isSmtp ? 'smtp' : 'mail', [
                'setHost'       => $this->siteSettings['set_host']['value'] ?? '',
                'setPort'       => (int)($this->siteSettings['set_port']['value'] ?? 25),
                'setEncryption' => $this->siteSettings['set_encryption']['value'] ?? '',
                'setUsername'   => $this->siteSettings['set_username']['value'] ?? '',
                'setPassword'   => $this->siteSettings['set_password']['value'] ?? '',
            ]);

            $senderEmail = $this->siteSettings['mail_sender']['value'] ?? 'noreply@votresite.com';

            try {
                $mailer->sendTemplate(
                    'front',
                    'emails/reset_password.tpl',
                    ['user' => $user, 'reset_link' => $resetLink],
                    'Réinitialisation de votre mot de passe',
                    'Service Web <' . $senderEmail . '>',
                    [$user['email'] => $user['firstname']],
                    [],
                    $senderEmail
                );
            } catch (\Throwable $e) {
                $this->logger->log("Erreur SMTP Oubli MDP : " . $e->getMessage(), "error");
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
        $token = $_GET['token'] ?? '';
        $idAccount = $this->db->verifyResetToken($token);

        if (!$idAccount) {
            // Token invalide ou expiré
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login?error=token_invalid');
        }

        $this->view->assign('reset_token', $token);
        $this->view->display('reset.tpl');
    }

    /**
     * Traite la sauvegarde du nouveau mot de passe
     */
    private function processReset(): void
    {
        if (ob_get_length()) ob_clean();

        $token = $_POST['token'] ?? '';
        $form = FormTool::arrayClean($_POST['account'] ?? [], 'content');

        if (empty($form['password']) || empty($form['password_confirm'])) {
            $this->jsonResponse(false, 'Veuillez remplir tous les champs.');
        }

        if ($form['password'] !== $form['password_confirm']) {
            $this->jsonResponse(false, 'Les mots de passe ne correspondent pas.');
        }

        $idAccount = $this->db->verifyResetToken($token);

        if (!$idAccount) {
            $this->jsonResponse(false, 'Le lien de réinitialisation est invalide ou a expiré.');
        }

        $newHash = password_hash($form['password'], PASSWORD_DEFAULT);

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
     * Initialise la configuration Hybridauth
     */
    private function getHybridauthConfig(): array
    {
        $dbConfig = $this->db->getSocialConfig();
        $baseUrl = rtrim((string)$this->view->getTemplateVars('site_url'), '/');
        $iso = $this->currentLang['iso_lang'] ?? 'fr';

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
        $provider = $_GET['provider'] ?? '';

        if (empty($provider)) {
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login');
        }

        try {
            // Autoload Composer requis (le chemin dépend de votre structure exacte)
            $autoloadPath = ROOT_DIR . 'plugins/Magixaccount/vendor/autoload.php';
            if (!file_exists($autoloadPath)) {
                throw new \Exception("Librairie Hybridauth manquante. Avez-vous lancé 'composer require hybridauth/hybridauth' ?");
            }
            require_once $autoloadPath;

            $config = $this->getHybridauthConfig();
            $hybridauth = new \Hybridauth\Hybridauth($config);

            // Cette ligne redirige automatiquement vers Google/LinkedIn
            $adapter = $hybridauth->authenticate($provider);

            // On ne devrait jamais arriver ici si la redirection réussit
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/social_callback?provider=' . $provider);

        } catch (\Exception $e) {
            $this->logger->log("Erreur Social Login Init: " . $e->getMessage(), "error");
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login?error=social_init');
        }
    }

    /**
     * Route de retour depuis Google/LinkedIn
     */
    private function social_callback(): void
    {
        $provider = (string)($_GET['provider'] ?? '');

        if (empty($provider)) {
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login');
        }

        try {
            require_once ROOT_DIR . 'plugins/Magixaccount/vendors/vendor/autoload.php';

            $config = $this->getHybridauthConfig();
            $hybridauth = new \Hybridauth\Hybridauth($config);

            // On récupère la connexion établie
            // On récupère la connexion établie
            $adapter = $hybridauth->authenticate($provider);
            $userProfile = $adapter->getUserProfile();

            // Déconnexion d'Hybridauth (on gère la session nous-mêmes avec Magix)
            $adapter->disconnect();

            // Force le type en string
            $providerUid = (string)($userProfile->identifier ?? '');
            $email = (string)($userProfile->email ?? '');
            $firstName = (string)($userProfile->firstName ?? '');
            $lastName = (string)($userProfile->lastName ?? '');

            // CORRECTION DE SÉCURITÉ (A2) : Vérification stricte de l'e-mail
            $emailVerified = $userProfile->emailVerified ?? false;

            if (empty($email)) {
                throw new \Exception("L'e-mail est requis mais non fourni par le réseau social.");
            }

            // On vérifie que le fournisseur garantit la propriété de l'e-mail
            if ($emailVerified !== true && $emailVerified !== 'true' && $emailVerified !== 1) {
                // Certains fournisseurs renvoient parfois des strings ou des entiers
                $this->logger->log("Tentative de connexion sociale bloquée : L'adresse e-mail ({$email}) n'est pas vérifiée chez le fournisseur ({$provider}).", "security");
                $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login?error=email_not_verified');
            }

            if (empty($providerUid)) {
                throw new \Exception("L'identifiant unique du réseau social est introuvable.");
            }

            // 1. L'utilisateur a-t-il déjà connecté ce réseau social ?
            $user = $this->db->getUserBySocialProvider($provider, $providerUid);

            if (!$user) {
                // 2. L'email existe-t-il déjà pour un compte classique ?
                $user = $this->db->getUserByEmail($email);

                if ($user) {
                    // Le compte classique existe, on lie simplement le réseau social
                    $this->db->linkSocialAccount((int)$user['id_account'], $provider, $providerUid);
                } else {
                    // 3. Nouveau visiteur absolu -> Création d'un compte à la volée !

                    // LECTURE DE LA CONFIGURATION POUR LE STATUT ACTIF
                    $dbConfig = $this->db->getSocialConfig();
                    $isManualValidation = (isset($dbConfig['manual_validation']) && (int)$dbConfig['manual_validation'] === 1);

                    // Mot de passe vide puisqu'il se connectera toujours via le réseau social
                    $newAccountData = [
                        'email'         => $email,
                        'password_hash' => null,
                        'firstname'     => $firstName,
                        'lastname'      => $lastName,
                        'is_active'     => $isManualValidation ? 0 : 1
                    ];

                    if ($this->db->createAccount($newAccountData)) {
                        // On relit la base pour avoir l'ID fraîchement créé
                        $user = $this->db->getUserByEmail($email);
                        $this->db->linkSocialAccount((int)$user['id_account'], $provider, $providerUid);
                    } else {
                        throw new \Exception("Impossible de créer le compte Magix.");
                    }
                }
            }

            // 4. On connecte le client via le système Magix
            if ((int)$user['is_active'] === 0) {
                // Blocage si le compte n'est pas actif, avec distinction du motif
                $errorType = (isset($isManualValidation) && $isManualValidation) ? 'account_pending' : 'account_disabled';
                $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login?error=' . $errorType);
            }

            $this->sessionManager->regenerate();
            $this->sessionManager->set('id_account', (int)$user['id_account']);
            $this->sessionManager->set('email', $user['email']);

            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/profile');

        } catch (\Exception $e) {
            $this->logger->log("Erreur Social Callback ($provider): " . $e->getMessage(), "error");
            $this->redirect('/' . $this->currentLang['iso_lang'] . '/magixaccount/login?error=social_failed');
        }
    }
}