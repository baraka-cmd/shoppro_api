<?php

namespace App\Notifications;

use App\Models\Order\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Notification : OrderStatusChangedNotification
 *
 * Notifie le client à chaque changement de statut d'un colis ou retour.
 *
 * Événements supportés :
 *   - accepted  : Le vendeur a accepté la commande
 *   - preparing : Le vendeur prépare le colis
 *   - shipped   : Le colis a été expédié (avec tracking)
 *   - cancelled : Le vendeur a annulé la commande
 *   - delivered : Le colis a été livré (bonus)
 *
 * Canaux :
 *   - Mail (email au client)
 *   - Le service client persiste séparément la notification in-app,
 *     car la table notifications est une table applicative personnalisée.
 *
 * ⚠️ Queue :
 *   La notification est mise en queue pour ne pas bloquer la requête.
 *   → Le client reçoit la notif dans les secondes suivantes.
 *
 * Sécurité :
 *   - Ne contient AUCUNE donnée sensible (pas de mot de passe, pas de token)
 *   - L'URL de tracking est vérifiée avant inclusion
 *
 * @package App\Notifications
 */
class OrderStatusChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Timeout en secondes pour le job en queue.
     */
    public int $timeout = 30;

    /**
     * Nombre de tentatives en cas d'échec.
     */
    public int $tries = 3;

    /**
     * La commande concernée.
     */
    private Order $order;

    /**
     * L'événement déclenché (accepted, preparing, shipped, cancelled, delivered).
     */
    private string $event;

    /**
     * L'ID du vendeur qui a déclenché l'événement.
     */
    private ?int $sellerId;

    /**
     * Données additionnelles (ex: tracking_number, carrier, reason...).
     */
    private array $extra;

    /**
     * Constructeur.
     */
    public function __construct(
        Order $order,
        string $event,
        ?int $sellerId,
        array $extra = []
    ) {
        $this->order = $order;
        $this->event = $event;
        $this->sellerId = $sellerId;
        $this->extra = $extra;
    }

    /**
     * Canaux de diffusion.
     *
     * @param object $notifiable
     * @return array<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Payload in-app consommé par CustomerOrderNotificationService.
     *
     * @param object $notifiable
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type'            => 'order_status_changed',
            'event'           => $this->event,
            'order_id'        => $this->order->id,
            'order_number'    => $this->order->order_number,
            'title'           => $this->getTitle(),
            'message'         => $this->getMessage(),
            'icon'            => $this->getIcon(),
            'color'           => $this->getColor(),
            'action_url'      => '/orders/' . $this->order->id,
            'extra'           => $this->buildExtraData(),
            'created_at'      => now()->toIso8601String(),
        ];
    }

    /**
     * Représentation pour l'email.
     *
     * @param object $notifiable
     * @return MailMessage
     */
    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage())
            ->subject($this->getTitle() . ' - ' . $this->order->order_number)
            ->greeting('Bonjour ' . ($notifiable->name ?? 'Client') . ',')
            ->line($this->getMessage())
            ->line('**Numéro de commande :** ' . $this->order->order_number);

        // Ajout du tracking si expédié
        $hasTrackingAction = $this->event === 'shipped'
            && !empty($this->extra['tracking_url'])
            && $this->isValidUrl($this->extra['tracking_url']);

        if ($this->event === 'shipped' && !empty($this->extra['tracking_number'])) {
            $mail->line('**Numéro de suivi :** ' . $this->extra['tracking_number']);

            if (!empty($this->extra['carrier'])) {
                $mail->line('**Transporteur :** ' . $this->upperCarrier($this->extra['carrier']));
            }

            if ($hasTrackingAction) {
                $mail->action('Suivre mon colis', $this->extra['tracking_url']);
            }
        }

        // Ajout du motif si annulation ou décision de retour
        if ($this->event === 'cancelled' && !empty($this->extra['reason'])) {
            $mail->line('**Motif :** ' . $this->extra['reason']);
        }

        if (in_array($this->event, ['return_approved', 'return_rejected'], true)) {
            $mail->line('**Article concerné :** #' . ($this->extra['order_item_id'] ?? ''));
            $mail->line('**Quantité :** ' . ($this->extra['quantity'] ?? 0));
            if (!empty($this->extra['review_note'])) {
                $mail->line('**Réponse :** ' . $this->extra['review_note']);
            }
        }

        $mail->line('Merci de votre confiance !')
             ->salutation('L\'équipe ShopPro');

        if (!$hasTrackingAction) {
            $mail->action(
                'Voir ma commande',
                config('app.frontend_url', config('app.url')) . '/orders/' . $this->order->id,
            );
        }

        return $mail;
    }

    // ============================================
    // TITRES ET MESSAGES
    // ============================================

    /**
     * Titre de la notification selon l'événement.
     */
    private function getTitle(): string
    {
        return match ($this->event) {
            'accepted'  => '✅ Un vendeur a accepté vos articles',
            'preparing' => '📦 Un colis est en préparation',
            'shipped'   => '🚚 Un colis de votre commande a été expédié',
            'delivered' => '🎉 Un colis de votre commande a été livré',
            'cancelled' => '❌ Des articles de votre commande ont été annulés',
            'return_approved' => '✅ Votre demande de retour a été approuvée',
            'return_rejected' => '❌ Votre demande de retour a été refusée',
            default     => '📬 Mise à jour de votre commande',
        };
    }

    /**
     * Message détaillé selon l'événement.
     */
    private function getMessage(): string
    {
        $sellerName = $this->getSellerShopName();
        $orderNumber = $this->order->order_number;

        return match ($this->event) {
            'accepted'  => "La boutique {$sellerName} a accepté les articles de votre commande {$orderNumber}.",
            'preparing' => "La boutique {$sellerName} prépare le colis de votre commande {$orderNumber}.",
            'shipped'   => "Le colis de {$sellerName} pour la commande {$orderNumber} a été expédié. Numéro de suivi : " . ($this->extra['tracking_number'] ?? 'N/A'),
            'delivered' => "Le colis de {$sellerName} pour la commande {$orderNumber} a été livré.",
            'cancelled' => "La boutique {$sellerName} a annulé des articles de votre commande {$orderNumber}. Raison : " . ($this->extra['reason'] ?? 'Non spécifiée'),
            'return_approved' => "La demande de retour de l’article #"
                . ($this->extra['order_item_id'] ?? '')
                . " (quantité : " . ($this->extra['quantity'] ?? 0)
                . ") pour la commande {$orderNumber} a été approuvée.",
            'return_rejected' => "La demande de retour de l’article #"
                . ($this->extra['order_item_id'] ?? '')
                . " (quantité : " . ($this->extra['quantity'] ?? 0)
                . ") pour la commande {$orderNumber} a été refusée.",
            default     => "Le statut de votre commande {$orderNumber} a été mis à jour.",
        };
    }

    /**
     * Icône Material Icons pour l'app Flutter.
     */
    private function getIcon(): string
    {
        return match ($this->event) {
            'accepted'  => 'check_circle',
            'preparing' => 'inventory_2',
            'shipped'   => 'local_shipping',
            'delivered' => 'celebration',
            'cancelled' => 'cancel',
            'return_approved' => 'assignment_return',
            'return_rejected' => 'assignment_return',
            default     => 'notifications',
        };
    }

    /**
     * Couleur hexadécimale pour l'app Flutter.
     */
    private function getColor(): string
    {
        return match ($this->event) {
            'accepted'  => '#10B981', // success
            'preparing' => '#8B5CF6', // violet
            'shipped'   => '#3B82F6', // info
            'delivered' => '#10B981', // success
            'cancelled' => '#EF4444', // error
            'return_approved' => '#10B981',
            'return_rejected' => '#EF4444',
            default     => '#6B7280', // gray
        };
    }

    // ============================================
    // HELPERS
    // ============================================

    /**
     * Nom de la boutique du vendeur (pour personnaliser le message).
     */
    private function getSellerShopName(): string
    {
        if (!empty($this->extra['seller_name'])) {
            return (string) $this->extra['seller_name'];
        }
        if ($this->sellerId === null) {
            return 'ShopPro';
        }
        $seller = \App\Models\User::find($this->sellerId);
        return $seller?->sellerProfile?->shop_name ?? 'notre partenaire';
    }

    /**
     * Construit les données additionnelles (payload pour l'app).
     */
    private function buildExtraData(): array
    {
        $data = [];

        $data['shipment_id'] = $this->extra['shipment_id'] ?? null;
        $data['seller_name'] = $this->extra['seller_name'] ?? $this->getSellerShopName();
        $data['items_count'] = $this->extra['items_count'] ?? 0;

        if ($this->event === 'shipped') {
            $data['tracking_number'] = $this->extra['tracking_number'] ?? null;
            $data['carrier']         = $this->extra['carrier'] ?? null;
            $data['tracking_url']    = $this->extra['tracking_url'] ?? null;
        }

        if ($this->event === 'cancelled') {
            $data['reason'] = $this->extra['reason'] ?? null;
            $data['items_count'] = $this->extra['items_count'] ?? 0;
        }

        if (in_array($this->event, ['return_approved', 'return_rejected'], true)) {
            $data['order_item_id'] = $this->extra['order_item_id'] ?? null;
            $data['quantity'] = $this->extra['quantity'] ?? 0;
            $data['review_note'] = $this->extra['review_note'] ?? null;
        }

        return $data;
    }

    /**
     * Met en majuscules le nom du transporteur.
     */
    private function upperCarrier(string $carrier): string
    {
        return strtoupper(str_replace('_', ' ', $carrier));
    }

    /**
     * Vérifie qu'une URL est valide et sécurisée.
     */
    private function isValidUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        // Seulement HTTPS autorisé (sécurité)
        return str_starts_with($url, 'https://');
    }
}