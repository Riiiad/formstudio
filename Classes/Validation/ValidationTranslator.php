<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation;

use TYPO3\CMS\Core\Authentication\AbstractUserAuthentication;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class ValidationTranslator
{
    public const FRONTEND_XLF = 'EXT:formstudio/Resources/Private/Language/locallang_frontend.xlf';
    public const BUILDER_XLF = 'EXT:formstudio/Resources/Private/Language/locallang_builder.xlf';

    /**
     * @var array<string, array<string, string>>
     */
    private const FRONTEND_MESSAGES = [
        'en' => [
            'validation.required' => '%s is required.',
            'validation.email' => 'Please enter a valid email address for %s.',
            'validation.accepted' => 'Please accept %s.',
            'validation.in' => '%s contains an invalid selection.',
            'validation.confirm' => '%s does not match %s.',
            'validation.date_invalid' => '%s must be a valid date.',
            'validation.date_before' => '%s must be before %s.',
            'validation.date_after' => '%s must be after %s.',
            'validation.date_between' => '%s must be between %s and %s.',
            'validation.altcha_missing' => 'Please complete the security verification for %s.',
            'validation.altcha_invalid' => 'Security verification for %s failed or has expired. Please try again.',
            'validation.length_min' => '%s must be at least %d characters long.',
            'validation.length_max' => '%s cannot exceed %d characters.',
            'validation.min' => '%s must be at least %s.',
            'validation.max' => '%s must be at most %s.',
            'validation.between' => '%s must be between %s and %s.',
            'validation.number' => '%s must be a valid number.',
            'validation.url' => '%s must be a valid URL.',
            'validation.alpha' => '%s may only contain alphabetical characters.',
            'validation.alphanumeric' => '%s may only contain letters and numbers.',
            'validation.matches' => '%s is not in the required format.',
            'validation.file_invalid' => 'File uploaded for %s is invalid.',
            'validation.file_mime' => 'File uploaded for %s has an invalid MIME type. Allowed: %s.',
            'validation.file_mime_detected' => 'File uploaded for %s has an invalid MIME type (%s). Allowed: %s.',
            'validation.file_size' => 'File uploaded for %s exceeds the maximum allowed size of %s.',
            'validation.file_size_bytes' => 'File uploaded for %s exceeds the maximum allowed size of %d bytes.',
            'validation.file_too_many' => 'Too many files uploaded for %s (maximum %d allowed).',
            'validation.file_extension' => 'File uploaded for %s has a disallowed file extension.',
            'validation.file_upload_error' => 'File upload failed for %s (upload error code %d).',
            'validation.file_stage_error' => 'Unable to stage uploaded file for %s.',
            'validation.file_stream_error' => 'Unable to process uploaded file stream for %s.',
            'validation.file_mime_none_allowed' => 'Files cannot be uploaded for %s because no file type is allowed for this field. Please contact the site owner.',
            'error.csrf_invalid' => 'Invalid or expired security token. Please reload the page and try again.',
            'error.rate_limit' => 'Too many submission attempts. Please wait a moment before retrying.',
            'error.rate_limit_challenge' => 'Too many challenge requests. Please wait a moment before retrying.',
            'error.rate_limit_schema' => 'Too many schema requests. Please wait a moment before retrying.',
            'error.rate_limit_token' => 'Too many token requests. Please wait a moment before retrying.',
            'error.missing_form_uid' => 'Missing formUid parameter.',
            'error.form_not_found' => 'Requested form configuration does not exist.',
            'error.unexpected' => 'An unexpected error occurred while processing your submission. Please try again later.',
            'error.submission_failed' => 'Submission could not be processed.',
            'error.network' => 'A network error occurred while submitting the form.',
            'ui.next' => 'Next',
            'ui.previous' => 'Back',
            'ui.review_step' => 'Review & Confirm',
            'ui.summary_heading' => 'Please review your information',
            'ui.summary_empty' => 'No values entered yet.',
            'ui.yes' => 'Yes',
            'ui.no' => 'No',
            'ui.success_default' => 'Thank you! Your submission has been received.',
            'ui.success_download' => 'Thank you! Your download is ready.',
            'ui.noscript' => 'Please enable JavaScript to render and submit this form.',
            'ui.download_default' => 'Download',
            'ui.download_file' => 'Download file',
            'ui.download_named' => 'Download %s',
            'altcha.idle' => 'I am not a robot',
            'altcha.verifying' => 'Verifying Proof-of-Work…',
            'altcha.verified' => 'Verified',
            'altcha.error_retry' => 'Verification failed — click to retry',
            'altcha.error_crypto' => 'Browser Web Crypto API requires HTTPS (or localhost) to complete verification.',
            'altcha.error_http' => 'Challenge endpoint returned HTTP %s',
            'altcha.error_malformed' => 'Malformed ALTCHA challenge payload.',
            'altcha.error_solve' => 'Could not solve Proof-of-Work challenge.',
            'altcha.error_generic' => 'Verification failed. Please retry.',
            'altcha.badge_title' => 'Privacy-friendly Proof-of-Work anti-bot verification',
            'email.default_subject' => 'New Form Submission: %s',
            'email.introduction' => 'A new submission has been received for form "%s".',
            'email.column.field' => 'Field',
            'email.column.value' => 'Submitted Value',
            'email.value.yes' => 'Yes',
            'email.value.no' => 'No',
        ],
        'de' => [
            'validation.required' => '%s ist ein Pflichtfeld.',
            'validation.email' => 'Bitte geben Sie eine gültige E-Mail-Adresse für %s ein.',
            'validation.accepted' => 'Bitte akzeptieren Sie %s.',
            'validation.in' => '%s enthält eine ungültige Auswahl.',
            'validation.confirm' => '%s stimmt nicht mit %s überein.',
            'validation.date_invalid' => '%s muss ein gültiges Datum sein.',
            'validation.date_before' => '%s muss vor dem %s liegen.',
            'validation.date_after' => '%s muss nach dem %s liegen.',
            'validation.date_between' => '%s muss zwischen %s und %s liegen.',
            'validation.altcha_missing' => 'Bitte schließen Sie die Sicherheitsprüfung für %s ab.',
            'validation.altcha_invalid' => 'Die Sicherheitsprüfung für %s ist fehlgeschlagen oder abgelaufen. Bitte versuchen Sie es erneut.',
            'validation.length_min' => '%s muss mindestens %d Zeichen lang sein.',
            'validation.length_max' => '%s darf maximal %d Zeichen lang sein.',
            'validation.min' => '%s muss mindestens %s betragen.',
            'validation.max' => '%s darf höchstens %s betragen.',
            'validation.between' => '%s muss zwischen %s und %s liegen.',
            'validation.number' => '%s muss eine gültige Zahl sein.',
            'validation.url' => '%s muss eine gültige URL sein.',
            'validation.alpha' => '%s darf nur Buchstaben enthalten.',
            'validation.alphanumeric' => '%s darf nur Buchstaben und Zahlen enthalten.',
            'validation.matches' => '%s entspricht nicht dem erforderlichen Format.',
            'validation.file_invalid' => 'Die für %s hochgeladene Datei ist ungültig.',
            'validation.file_mime' => 'Die für %s hochgeladene Datei hat einen ungültigen MIME-Typ. Erlaubt: %s.',
            'validation.file_mime_detected' => 'Die für %s hochgeladene Datei hat einen ungültigen MIME-Typ (%s). Erlaubt: %s.',
            'validation.file_size' => 'Die für %s hochgeladene Datei überschreitet die maximal zulässige Größe von %s.',
            'validation.file_size_bytes' => 'Die für %s hochgeladene Datei überschreitet die maximal zulässige Größe von %d Bytes.',
            'validation.file_too_many' => 'Zu viele Dateien für %s hochgeladen (maximal %d erlaubt).',
            'validation.file_extension' => 'Die für %s hochgeladene Datei hat eine unzulässige Dateiendung.',
            'validation.file_upload_error' => 'Datei-Upload für %s fehlgeschlagen (Upload-Fehlercode %d).',
            'validation.file_stage_error' => 'Die hochgeladene Datei für %s konnte nicht zwischengespeichert werden.',
            'validation.file_stream_error' => 'Der Dateistream für %s konnte nicht verarbeitet werden.',
            'validation.file_mime_none_allowed' => 'Für %s können keine Dateien hochgeladen werden, da für dieses Feld kein Dateityp erlaubt ist. Bitte wenden Sie sich an die Betreiber der Website.',
            'error.csrf_invalid' => 'Ungültiges oder abgelaufenes Sicherheitstoken. Bitte laden Sie die Seite neu und versuchen Sie es erneut.',
            'error.rate_limit' => 'Zu viele Übermittlungsversuche. Bitte warten Sie einen Moment, bevor Sie es erneut versuchen.',
            'error.rate_limit_challenge' => 'Zu viele Sicherheitsabfragen. Bitte warten Sie einen Moment, bevor Sie es erneut versuchen.',
            'error.rate_limit_schema' => 'Zu viele Schema-Anfragen. Bitte warten Sie einen Moment, bevor Sie es erneut versuchen.',
            'error.rate_limit_token' => 'Zu viele Token-Anfragen. Bitte warten Sie einen Moment, bevor Sie es erneut versuchen.',
            'error.missing_form_uid' => 'Fehlender Parameter formUid.',
            'error.form_not_found' => 'Die angeforderte Formularkonfiguration existiert nicht.',
            'error.unexpected' => 'Bei der Verarbeitung Ihrer Einsendung ist ein unerwarteter Fehler aufgetreten. Bitte versuchen Sie es später erneut.',
            'error.submission_failed' => 'Die Einsendung konnte nicht verarbeitet werden.',
            'error.network' => 'Beim Absenden des Formulars ist ein Netzwerkfehler aufgetreten.',
            'ui.next' => 'Weiter',
            'ui.previous' => 'Zurück',
            'ui.review_step' => 'Prüfen & Bestätigen',
            'ui.summary_heading' => 'Bitte überprüfen Sie Ihre Angaben',
            'ui.summary_empty' => 'Noch keine Werte eingegeben.',
            'ui.yes' => 'Ja',
            'ui.no' => 'Nein',
            'ui.success_default' => 'Vielen Dank! Ihre Einsendung wurde übermittelt.',
            'ui.success_download' => 'Vielen Dank! Ihr Download ist bereit.',
            'ui.noscript' => 'Bitte aktivieren Sie JavaScript, um dieses Formular anzuzeigen und abzusenden.',
            'ui.download_default' => 'Herunterladen',
            'ui.download_file' => 'Datei herunterladen',
            'ui.download_named' => '%s herunterladen',
            'altcha.idle' => 'Ich bin kein Roboter',
            'altcha.verifying' => 'Proof-of-Work wird überprüft…',
            'altcha.verified' => 'Bestätigt',
            'altcha.error_retry' => 'Überprüfung fehlgeschlagen — zum Wiederholen klicken',
            'altcha.error_crypto' => 'Die Browser-Web-Crypto-API erfordert HTTPS (oder localhost), um die Überprüfung abzuschließen.',
            'altcha.error_http' => 'Challenge-Endpunkt meldete HTTP %s',
            'altcha.error_malformed' => 'Fehlerhafte ALTCHA-Challenge-Daten.',
            'altcha.error_solve' => 'Proof-of-Work-Challenge konnte nicht gelöst werden.',
            'altcha.error_generic' => 'Überprüfung fehlgeschlagen. Bitte versuchen Sie es erneut.',
            'altcha.badge_title' => 'Datenschutzfreundliche Proof-of-Work-Bot-Prüfung',
            'email.default_subject' => 'Neue Formulareinsendung: %s',
            'email.introduction' => 'Es ist eine neue Einsendung für das Formular „%s“ eingegangen.',
            'email.column.field' => 'Feld',
            'email.column.value' => 'Übermittelter Wert',
            'email.value.yes' => 'Ja',
            'email.value.no' => 'Nein',
        ],
        'fr' => [
            'validation.required' => '%s est obligatoire.',
            'validation.email' => 'Veuillez saisir une adresse e-mail valide pour %s.',
            'validation.accepted' => 'Veuillez accepter %s.',
            'validation.in' => '%s contient une sélection invalide.',
            'validation.confirm' => '%s ne correspond pas à %s.',
            'validation.date_invalid' => '%s doit être une date valide.',
            'validation.date_before' => '%s doit être antérieure au %s.',
            'validation.date_after' => '%s doit être postérieure au %s.',
            'validation.date_between' => '%s doit être comprise entre %s et %s.',
            'validation.altcha_missing' => 'Veuillez compléter la vérification de sécurité pour %s.',
            'validation.altcha_invalid' => 'La vérification de sécurité pour %s a échoué ou expiré. Veuillez réessayer.',
            'validation.length_min' => '%s doit contenir au moins %d caractères.',
            'validation.length_max' => '%s ne peut pas dépasser %d caractères.',
            'validation.min' => '%s doit être supérieur ou égal à %s.',
            'validation.max' => '%s doit être inférieur ou égal à %s.',
            'validation.between' => '%s doit être compris entre %s et %s.',
            'validation.number' => '%s doit être un nombre valide.',
            'validation.url' => '%s doit être une URL valide.',
            'validation.alpha' => '%s ne peut contenir que des caractères alphabétiques.',
            'validation.alphanumeric' => '%s ne peut contenir que des lettres et des chiffres.',
            'validation.matches' => '%s n\'est pas au format requis.',
            'validation.file_invalid' => 'Le fichier téléversé pour %s est invalide.',
            'validation.file_mime' => 'Le fichier téléversé pour %s a un type MIME invalide. Autorisés : %s.',
            'validation.file_mime_detected' => 'Le fichier téléversé pour %s a un type MIME invalide (%s). Autorisés : %s.',
            'validation.file_size' => 'Le fichier téléversé pour %s dépasse la taille maximale autorisée de %s.',
            'validation.file_size_bytes' => 'Le fichier téléversé pour %s dépasse la taille maximale autorisée de %d octets.',
            'validation.file_too_many' => 'Trop de fichiers téléversés pour %s (maximum %d autorisés).',
            'validation.file_extension' => 'Le fichier téléversé pour %s possède une extension non autorisée.',
            'validation.file_upload_error' => 'Échec du téléversement du fichier pour %s (code d\'erreur %d).',
            'validation.file_stage_error' => 'Impossible de préparer le fichier téléversé pour %s.',
            'validation.file_stream_error' => 'Impossible de traiter le flux du fichier téléversé pour %s.',
            'validation.file_mime_none_allowed' => 'Aucun fichier ne peut être téléversé pour %s car aucun type de fichier n\'est autorisé pour ce champ. Veuillez contacter l\'administrateur du site.',
            'error.csrf_invalid' => 'Jeton de sécurité invalide ou expiré. Veuillez recharger la page et réessayer.',
            'error.rate_limit' => 'Trop de tentatives d\'envoi. Veuillez patienter un instant avant de réessayer.',
            'error.rate_limit_challenge' => 'Trop de requêtes de défi de sécurité. Veuillez patienter un instant avant de réessayer.',
            'error.rate_limit_schema' => 'Trop de requêtes de schéma. Veuillez patienter un instant avant de réessayer.',
            'error.rate_limit_token' => 'Trop de requêtes de jeton. Veuillez patienter un instant avant de réessayer.',
            'error.missing_form_uid' => 'Paramètre formUid manquant.',
            'error.form_not_found' => 'La configuration de formulaire demandée n\'existe pas.',
            'error.unexpected' => 'Une erreur inattendue s\'est produite lors du traitement de votre soumission. Veuillez réessayer plus tard.',
            'error.submission_failed' => 'La soumission n\'a pas pu être traitée.',
            'error.network' => 'Une erreur réseau s\'est produite lors de l\'envoi du formulaire.',
            'ui.next' => 'Suivant',
            'ui.previous' => 'Retour',
            'ui.review_step' => 'Vérifier et confirmer',
            'ui.summary_heading' => 'Veuillez vérifier vos informations',
            'ui.summary_empty' => 'Aucune valeur saisie pour le moment.',
            'ui.yes' => 'Oui',
            'ui.no' => 'Non',
            'ui.success_default' => 'Merci ! Votre formulaire a bien été envoyé.',
            'ui.success_download' => 'Merci ! Votre téléchargement est prêt.',
            'ui.noscript' => 'Veuillez activer JavaScript pour afficher et envoyer ce formulaire.',
            'ui.download_default' => 'Télécharger',
            'ui.download_file' => 'Télécharger le fichier',
            'ui.download_named' => 'Télécharger %s',
            'altcha.idle' => 'Je ne suis pas un robot',
            'altcha.verifying' => 'Vérification de la preuve de travail…',
            'altcha.verified' => 'Vérifié',
            'altcha.error_retry' => 'Échec de la vérification — cliquez pour réessayer',
            'altcha.error_crypto' => 'L\'API Web Crypto du navigateur nécessite HTTPS (ou localhost) pour effectuer la vérification.',
            'altcha.error_http' => 'Le point de terminaison du défi a renvoyé le code HTTP %s',
            'altcha.error_malformed' => 'Charge utile du défi ALTCHA malformée.',
            'altcha.error_solve' => 'Impossible de résoudre le défi de preuve de travail.',
            'altcha.error_generic' => 'Échec de la vérification. Veuillez réessayer.',
            'altcha.badge_title' => 'Vérification anti-bot par preuve de travail respectueuse de la vie privée',
            'email.default_subject' => 'Nouvelle soumission de formulaire : %s',
            'email.introduction' => 'Une nouvelle soumission a été reçue pour le formulaire « %s ».',
            'email.column.field' => 'Champ',
            'email.column.value' => 'Valeur saisie',
            'email.value.yes' => 'Oui',
            'email.value.no' => 'Non',
        ],
    ];

    /**
     * @var array<string, array<string, string>>
     */
    private const BACKEND_MESSAGES = [
        'en' => [
            'formstudio.a11y.missing_label' => 'WCAG 2.2 AA Violation: Interactive input "%s" (%s) lacks a visible "label" or explicit "aria-label".',
            'formstudio.a11y.placeholder_without_label' => 'WCAG 2.2 AA Warning: Input "%s" uses placeholder text without a visible label.',
            'formstudio.error.unauthorized' => 'Unauthorized backend access.',
            'formstudio.error.unauthorized_pid' => 'Unauthorized access to target storage page.',
            'formstudio.error.unauthorized_record' => 'Unauthorized access to existing form record.',
            'formstudio.error.invalid_form_uid' => 'Invalid form UID.',
            'formstudio.error.form_not_found' => 'Form record not found.',
            'formstudio.error.disallowed_schema' => 'Schema contains disallowed elements or attributes.',
            'formstudio.error.save_failed' => 'Failed to save form schema.',
            'formstudio.error.ai_prompt_empty' => 'Please enter a form description prompt.',
            'formstudio.error.ai_prompt_too_long' => 'Prompt exceeds maximum allowed length of %d characters.',
            'formstudio.error.ai_failed' => 'AI schema generation failed. Please check the TYPO3 log or AI configuration.',
            'formstudio.error.invalid_submission_uid' => 'Invalid submission UID.',
            'formstudio.error.submission_not_found' => 'Submission record not found.',
            'formstudio.error.decrypt_failed' => 'Unable to decrypt payload',
            'formstudio.form.untitled' => 'Untitled Form',
            'formstudio.csv.uid' => 'UID',
            'formstudio.csv.form' => 'Form',
            'formstudio.csv.storage_pid' => 'Storage PID',
            'formstudio.csv.submitted_at' => 'Submitted At (UTC)',
            'formstudio.csv.retention_expires' => 'Retention Expires (UTC)',
            'formstudio.csv.encrypted' => 'Encrypted',
            'formstudio.csv.no_ttl' => 'No TTL',
            'formstudio.common.yes' => 'Yes',
            'formstudio.common.no' => 'No',
        ],
        'de' => [
            'formstudio.a11y.missing_label' => 'WCAG 2.2 AA-Verstoß: Das interaktive Eingabefeld „%s“ (%s) besitzt kein sichtbares „label“ und kein explizites „aria-label“.',
            'formstudio.a11y.placeholder_without_label' => 'WCAG 2.2 AA-Warnung: Das Eingabefeld „%s“ verwendet Platzhaltertext ohne sichtbares Label.',
            'formstudio.error.unauthorized' => 'Unbefugter Backend-Zugriff.',
            'formstudio.error.unauthorized_pid' => 'Unbefugter Zugriff auf die Ziel-Speicherseite.',
            'formstudio.error.unauthorized_record' => 'Unbefugter Zugriff auf den vorhandenen Formulardatensatz.',
            'formstudio.error.invalid_form_uid' => 'Ungültige Formular-UID.',
            'formstudio.error.form_not_found' => 'Formulardatensatz nicht gefunden.',
            'formstudio.error.disallowed_schema' => 'Das Schema enthält unzulässige Elemente oder Attribute.',
            'formstudio.error.save_failed' => 'Das Formularschema konnte nicht gespeichert werden.',
            'formstudio.error.ai_prompt_empty' => 'Bitte geben Sie eine Formularbeschreibung ein.',
            'formstudio.error.ai_prompt_too_long' => 'Die Eingabe überschreitet die maximal zulässige Länge von %d Zeichen.',
            'formstudio.error.ai_failed' => 'Die KI-Schema-Generierung ist fehlgeschlagen. Bitte prüfen Sie das TYPO3-Protokoll oder die KI-Konfiguration.',
            'formstudio.error.invalid_submission_uid' => 'Ungültige Einsendungs-UID.',
            'formstudio.error.submission_not_found' => 'Einsendungsdatensatz nicht gefunden.',
            'formstudio.error.decrypt_failed' => 'Nutzdaten konnten nicht entschlüsselt werden',
            'formstudio.form.untitled' => 'Unbenanntes Formular',
            'formstudio.csv.uid' => 'UID',
            'formstudio.csv.form' => 'Formular',
            'formstudio.csv.storage_pid' => 'Speicher-PID',
            'formstudio.csv.submitted_at' => 'Eingesendet am (UTC)',
            'formstudio.csv.retention_expires' => 'Aufbewahrung endet am (UTC)',
            'formstudio.csv.encrypted' => 'Verschlüsselt',
            'formstudio.csv.no_ttl' => 'Kein Ablaufdatum',
            'formstudio.common.yes' => 'Ja',
            'formstudio.common.no' => 'Nein',
        ],
        'fr' => [
            'formstudio.a11y.missing_label' => 'Violation WCAG 2.2 AA : le champ interactif « %s » (%s) ne possède ni « label » visible ni « aria-label » explicite.',
            'formstudio.a11y.placeholder_without_label' => 'Avertissement WCAG 2.2 AA : le champ « %s » utilise un texte indicatif (placeholder) sans libellé visible.',
            'formstudio.error.unauthorized' => 'Accès backend non autorisé.',
            'formstudio.error.unauthorized_pid' => 'Accès non autorisé au dossier de stockage cible.',
            'formstudio.error.unauthorized_record' => 'Accès non autorisé à l\'enregistrement de formulaire existant.',
            'formstudio.error.invalid_form_uid' => 'UID de formulaire invalide.',
            'formstudio.error.form_not_found' => 'Enregistrement de formulaire introuvable.',
            'formstudio.error.disallowed_schema' => 'Le schéma contient des éléments ou des attributs non autorisés.',
            'formstudio.error.save_failed' => 'Échec de l\'enregistrement du schéma de formulaire.',
            'formstudio.error.ai_prompt_empty' => 'Veuillez saisir une description du formulaire.',
            'formstudio.error.ai_prompt_too_long' => 'La requête dépasse la longueur maximale autorisée de %d caractères.',
            'formstudio.error.ai_failed' => 'La génération du schéma par IA a échoué. Veuillez consulter les journaux TYPO3 ou la configuration IA.',
            'formstudio.error.invalid_submission_uid' => 'UID de soumission invalide.',
            'formstudio.error.submission_not_found' => 'Enregistrement de soumission introuvable.',
            'formstudio.error.decrypt_failed' => 'Impossible de déchiffrer les données',
            'formstudio.form.untitled' => 'Formulaire sans titre',
            'formstudio.csv.uid' => 'UID',
            'formstudio.csv.form' => 'Formulaire',
            'formstudio.csv.storage_pid' => 'PID de stockage',
            'formstudio.csv.submitted_at' => 'Soumis le (UTC)',
            'formstudio.csv.retention_expires' => 'Expiration de conservation (UTC)',
            'formstudio.csv.encrypted' => 'Chiffré',
            'formstudio.csv.no_ttl' => 'Aucune durée',
            'formstudio.common.yes' => 'Oui',
            'formstudio.common.no' => 'Non',
        ],
    ];

    /**
     * @var list<string>
     */
    private const FRONTEND_BUNDLE_KEYS = [
        'ui.next',
        'ui.previous',
        'ui.review_step',
        'ui.summary_heading',
        'ui.summary_empty',
        'ui.yes',
        'ui.no',
        'ui.success_default',
        'ui.success_download',
        'ui.noscript',
        'ui.download_default',
        'ui.download_file',
        'ui.download_named',
        'altcha.idle',
        'altcha.verifying',
        'altcha.verified',
        'altcha.error_retry',
        'altcha.error_crypto',
        'altcha.error_http',
        'altcha.error_malformed',
        'altcha.error_solve',
        'altcha.error_generic',
        'altcha.badge_title',
        'error.submission_failed',
        'error.network',
        'validation.altcha_missing',
    ];

    public function __construct(
        private readonly ?LanguageServiceFactory $languageServiceFactory = null,
    ) {}

    public static function normalizeLocale(mixed $locale): string
    {
        if ($locale instanceof SiteLanguage) {
            return (string)$locale->getLocale();
        }
        if (!is_string($locale)) {
            return 'en';
        }
        $trimmed = trim($locale);
        if ($trimmed === '' || preg_match('/^[a-zA-Z]{2,3}(?:[_-][a-zA-Z0-9]{2,8})*$/', $trimmed) !== 1) {
            return 'en';
        }

        $normalized = str_replace('-', '_', $trimmed);
        $parts = explode('_', $normalized);
        $parts[0] = strtolower($parts[0]);

        return implode('_', $parts);
    }

    /**
     * @param list<string|int|float> $args
     */
    public function resolve(
        string $key,
        array $args = [],
        SiteLanguage|string|null $locale = 'en',
        string $file = self::FRONTEND_XLF,
    ): string {
        $xlfKey = ($file === self::FRONTEND_XLF && !str_contains($key, '.'))
            ? 'validation.' . $key
            : $key;

        $normLocale = self::normalizeLocale($locale);
        $template = $this->resolveTemplateFromTypo3($xlfKey, $locale, $normLocale, $file);

        if ($template === null) {
            $shortLang = substr(strtolower($normLocale), 0, 2);
            if ($file === self::BUILDER_XLF) {
                $template = self::BACKEND_MESSAGES[$shortLang][$xlfKey]
                    ?? self::BACKEND_MESSAGES['en'][$xlfKey]
                    ?? $key;
            } else {
                $template = self::FRONTEND_MESSAGES[$shortLang][$xlfKey]
                    ?? self::FRONTEND_MESSAGES['en'][$xlfKey]
                    ?? $key;
            }
        }

        return self::formatTemplate($template, $args);
    }

    /**
     * @param list<string|int|float> $args
     */
    public static function translate(
        string $key,
        array $args = [],
        mixed $locale = 'en',
        string $file = self::FRONTEND_XLF,
    ): string {
        $typedLocale = ($locale instanceof SiteLanguage || is_string($locale)) ? $locale : 'en';
        return (new self())->resolve($key, $args, $typedLocale, $file);
    }

    /**
     * @param list<string|int|float> $args
     */
    public static function translateBackend(
        string $key,
        array $args = [],
        ?string $locale = null,
    ): string {
        $instance = new self();
        $factory = $instance->resolveLanguageServiceFactory();
        $normLocale = $locale !== null ? self::normalizeLocale($locale) : 'en';
        $template = null;

        if ($factory !== null) {
            try {
                $langService = $locale !== null
                    ? $factory->create($normLocale)
                    : $factory->createFromUserPreferences(
                        isset($GLOBALS['BE_USER']) && $GLOBALS['BE_USER'] instanceof AbstractUserAuthentication
                            ? $GLOBALS['BE_USER']
                            : null,
                    );
                $resolved = $langService->sL('LLL:' . self::BUILDER_XLF . ':' . $key);
                if ($resolved !== '') {
                    $template = $resolved;
                }
            } catch (\Throwable) {
                $template = null;
            }
        }

        if ($template === null) {
            $shortLang = substr(strtolower($normLocale), 0, 2);
            $template = self::BACKEND_MESSAGES[$shortLang][$key]
                ?? self::BACKEND_MESSAGES['en'][$key]
                ?? $key;
        }

        return self::formatTemplate($template, $args);
    }

    /**
     * @return array<string, string>
     */
    public function getFrontendI18nBundle(SiteLanguage|string|null $locale = 'en'): array
    {
        $bundle = [];
        foreach (self::FRONTEND_BUNDLE_KEYS as $key) {
            $bundle[$key] = $this->resolve($key, [], $locale, self::FRONTEND_XLF);
        }
        return $bundle;
    }

    private function resolveTemplateFromTypo3(
        string $xlfKey,
        SiteLanguage|string|null $locale,
        string $normLocale,
        string $file,
    ): ?string {
        $factory = $this->resolveLanguageServiceFactory();
        if ($factory === null) {
            return null;
        }

        try {
            $langService = $locale instanceof SiteLanguage
                ? $factory->createFromSiteLanguage($locale)
                : $factory->create($normLocale);
            $resolved = $langService->sL('LLL:' . $file . ':' . $xlfKey);
            return $resolved !== '' ? $resolved : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveLanguageServiceFactory(): ?LanguageServiceFactory
    {
        if ($this->languageServiceFactory !== null) {
            return $this->languageServiceFactory;
        }

        try {
            $container = GeneralUtility::getContainer();
            if ($container->has(LanguageServiceFactory::class)) {
                $factory = $container->get(LanguageServiceFactory::class);
                if ($factory instanceof LanguageServiceFactory) {
                    return $factory;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @param list<string|int|float> $args
     */
    private static function formatTemplate(string $template, array $args): string
    {
        if ($args === []) {
            return $template;
        }

        try {
            return vsprintf($template, $args);
        } catch (\ValueError) {
            return $template;
        }
    }
}
