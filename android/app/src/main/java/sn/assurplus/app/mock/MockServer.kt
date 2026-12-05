package sn.assurplus.app.mock

import android.content.Context
import kotlinx.coroutines.delay
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import okhttp3.HttpUrl.Companion.toHttpUrl
import sn.assurplus.app.core.format.DateText
import sn.assurplus.app.core.format.Money
import sn.assurplus.app.core.format.PhoneNumber
import sn.assurplus.app.core.model.*
import sn.assurplus.app.features.subscription.SubscriptionViewModel
import sn.assurplus.app.core.network.HttpRequest
import sn.assurplus.app.core.network.HttpResponse
import sn.assurplus.app.core.network.HttpTransport
import sn.assurplus.app.core.network.WalletLink
import java.time.Instant
import java.time.LocalDate
import java.util.UUID
import kotlin.math.atan2
import kotlin.math.cos
import kotlin.math.sin
import kotlin.math.sqrt

/** Shapes of the JSON files in `assets/mock` (shared with iOS `Resources/MockFixtures`). */
@Serializable
data class MockAccountFixture(
    val users: List<User>,
    val policy: PolicyDetail,
    val limits: Limits,
    val card: MemberCard,
    val dependents: DependentsResponse,
    val claims: List<Claim>,
    val payments: List<Payment>,
    val vault: List<VaultDocument>,
    val notifications: List<AppNotification>,
) {
    @Serializable
    data class User(val phone: String, val password: String, val me: Me)
}

@Serializable
data class MockCatalogFixture(
    val products: List<Product>,
    val questionnaire: HealthQuestionnaire,
    val paymentMethods: List<PaymentMethod>,
    val claimTypes: List<ClaimType>,
    val ocr: OCRResult,
    val legal: List<LegalDocument>,
    val notificationPreferences: NotificationPreferences,
)

@Serializable
data class MockProvidersFixture(val providers: List<Provider>)

object MockFixtures {
    inline fun <reified T> load(context: Context, name: String): T = decode(asset(context, name))

    inline fun <reified T> decode(text: String): T = JsonCoding.json.decodeFromString(text)

    fun asset(context: Context, name: String): String = context.assets.open("mock/$name.json").bufferedReader().use { it.readText() }
}

/**
 * In-process fake backend for the mock flavor and UI tests. It implements the OpenAPI contract on top of the JSON
 * fixtures and keeps state for the session (registration, quotes, payments, claims…). Port of the iOS
 * `MockServer`: same accounts, same fake business behaviour, kept out of the app on purpose.
 * Test credentials: see `android/README.md`. OTP code is always `123456`.
 */
class MockServer(
    /** Returns the text of `assets/mock/<name>.json` (a file reader in JVM unit tests). */
    fixtures: (String) -> String,
    private val latencyMs: Long = 350,
    private val qrLifetimeSeconds: Long = 60,
) : HttpTransport {
    constructor(context: Context, latencyMs: Long = 350, qrLifetimeSeconds: Long = 60) :
        this({ name -> MockFixtures.asset(context, name) }, latencyMs, qrLifetimeSeconds)

    companion object {
        const val BASE_URL = "https://mock.assurplus.local/v1"
        const val OTP_CODE = "123456"
    }

    data class Household(
        var policy: PolicyDetail?,
        var limits: Limits?,
        var card: MemberCard,
        var dependents: DependentsResponse,
        var claims: MutableList<Claim>,
        var payments: MutableList<Payment>,
        var vault: MutableList<VaultDocument>,
        var notifications: MutableList<AppNotification>,
        var preferences: NotificationPreferences,
    )

    data class Account(var me: Me, var password: String?, val householdId: String, val beneficiaryId: String)

    private data class Reply(val status: Int = 200, val body: ByteArray, val contentType: String = "application/json")
    private class Failure(val status: Int, val code: String, override val message: String, val fields: Map<String, String> = emptyMap()) : Exception()

    private val catalog: MockCatalogFixture = MockFixtures.decode(fixtures("mock-catalog"))
    private val providers: List<Provider> = runCatching { MockFixtures.decode<MockProvidersFixture>(fixtures("mock-providers")).providers }.getOrDefault(emptyList())
    private val engine = SubscriptionEngine(MockFixtures.decode(fixtures("mock-subscription")))

    private val accounts = mutableMapOf<String, Account>()
    private val households = mutableMapOf<String, Household>()
    private val accessTokens = mutableMapOf<String, String>()
    private val refreshTokens = mutableMapOf<String, String>()
    private val otpRequests = mutableMapOf<String, Pair<String, OTPPurpose>>()
    private val verifications = mutableMapOf<String, String>()
    /** One online-subscription application (`sub_applications`), kept for the session. */
    private class ApplicationRecord(
        val id: String,
        val number: String,
        val userId: String,
        var status: String,
        var productId: String,
        var coverageRate: Int?,
        var territoriality: String?,
        var members: List<ApplicationMember>,
        var general: List<SubscriptionAnswer>,
        val documents: MutableList<ApplicationDocument> = mutableListOf(),
        var message: Message? = null,
        var submittedAt: Instant? = null,
        var decidedAt: Instant? = null,
        var policy: ApplicationPolicy? = null,
        var finalEstimate: Estimate? = null,
        /** Mock auto-approval: set at submission, applied on the next `GET subscription/application`. */
        var reviewPending: Boolean = false,
        var invoiceNumber: String? = null,
        var paidAt: LocalDay? = null,
        /** `payBeforeReview`: provisional contract opened at a review submission (not in `GET policies`). */
        var provisional: ApplicationPolicy? = null,
        /** Payment received before the decision and held. */
        var held: Long = 0,
        var heldAt: Instant? = null,
        /** Refund owed (refusal, cancellation, accepted premium lower than the held payment). */
        var refund: Long = 0,
        var refundedAt: Instant? = null,
    )
    private val applications = mutableListOf<ApplicationRecord>()
    private val uploadNames = mutableMapOf<String, String>()
    private val pendingPaymentPolicy = mutableMapOf<String, String>()
    private var memberSequence = 184
    private val paymentPolls = mutableMapOf<String, Int>()
    private val ocrPolls = mutableMapOf<String, Int>()
    private val claimPolls = mutableMapOf<String, Int>()
    private val uploads = mutableMapOf<String, Pair<Long, java.io.ByteArrayOutputStream>>()
    private var counter = 1000
    private val lock = Any()

    init {
        val account: MockAccountFixture = MockFixtures.decode(fixtures("mock-account"))
        households["hh_demo"] = Household(
            account.policy, account.limits, account.card, account.dependents, account.claims.toMutableList(),
            account.payments.toMutableList(), account.vault.toMutableList(), account.notifications.toMutableList(),
            catalog.notificationPreferences,
        )
        val beneficiaryIds = mapOf("usr_principal" to "ben_awa", "usr_dependent" to "ben_moussa")
        for (user in account.users) {
            accounts[user.me.id] = Account(user.me, user.password, "hh_demo", beneficiaryIds[user.me.id] ?: "ben_awa")
        }
    }

    // Transport

    override suspend fun send(request: HttpRequest): HttpResponse {
        delay(latencyMs)
        val url = request.url.toHttpUrl()
        val base = BASE_URL.toHttpUrl()
        val parts = url.pathSegments.drop(base.pathSegments.size).filter { it.isNotEmpty() }
        val query = url.queryParameterNames.associateWith { url.queryParameter(it) ?: "" }
        return synchronized(lock) {
            try {
                val reply = route(request.method, parts, query, request)
                HttpResponse(reply.status, reply.body, reply.contentType)
            } catch (failure: Failure) {
                val body = buildJsonObject {
                    put("error", buildJsonObject {
                        put("code", failure.code)
                        put("message", failure.message)
                        put("fields", JsonObject(failure.fields.mapValues { JsonPrimitive(it.value) }))
                    })
                }
                HttpResponse(failure.status, body.toString().toByteArray(), "application/json")
            }
        }
    }

    private inline fun <reified T> json(value: T, status: Int = 200) =
        Reply(status, JsonCoding.json.encodeToString(value).toByteArray())

    private val empty get() = Reply(204, ByteArray(0))

    private inline fun <reified T> body(request: HttpRequest): T = try {
        JsonCoding.json.decodeFromString(request.body!!.decodeToString())
    } catch (e: Exception) {
        throw Failure(400, "bad_request", "Requête invalide.")
    }

    private fun nextId(prefix: String): String {
        counter += 1
        return "${prefix}_$counter"
    }

    private val notFound get() = Failure(404, "not_found", "Élément introuvable.")

    private val staticSegments = setOf(
        "me", "dashboard", "card", "qr-token", "wallet-pass", "google-wallet", "photo", "password", "notification-preferences",
        "deletion-request", "products", "health-questionnaire", "quotes", "policies", "conditions.pdf", "invoice.pdf",
        "subscription", "questionnaire", "application", "cancel",
        "termination-requests", "dependents", "requests", "payment-methods", "payments", "claim-types", "claims",
        "documents", "ocr", "submit", "vault", "file", "providers", "network.pdf", "notifications", "read-all",
        "read", "devices", "uploads", "feedback", "assistant", "messages", "prescriptions", "teleconsultations",
    )

    /** Fictional prescriptions, same as iOS (no prices: the member never sees them). */
    private val samplePrescriptions = listOf(
        Prescription(
            "ord_1", "ORD-7KQ2MX", LocalDay(2026, 11, 28), LocalDay(2027, 2, 26), ServerStatus("issued", "Émise"),
            "Dr Mamadou Sarr", "Clinique de la Madeleine", null,
            listOf(
                Prescription.Line("ol_1", "Amoxicilline 1 g comprimé", "1 comprimé matin et soir pendant 7 jours", 2, 0, 2),
                Prescription.Line("ol_2", "Paracétamol 500 mg comprimé", "1 à 2 comprimés si douleur, 3 fois par jour maximum", 1, 0, 1),
            ),
        ),
        Prescription(
            "ord_2", "ORD-3HT9WA", LocalDay(2026, 10, 14), LocalDay(2027, 1, 12), ServerStatus("partially_dispensed", "Partiellement délivrée"),
            "Dr Aïssatou Ba", "Cabinet médical Mermoz", null,
            listOf(Prescription.Line("ol_3", "Metformine 850 mg comprimé", "1 comprimé à chaque repas", 3, 1, 2)),
            listOf(Prescription.Dispensing(LocalDay(2026, 10, 15), "Pharmacie Mermoz")),
        ),
    )

    /** One teleconsultation that can be joined now, one completed. */
    private fun sampleTeleconsultations(now: Instant = Instant.now()) = listOf(
        Teleconsultation(
            "tlc_1", "TLC-8RN4QD", now.plusSeconds(5 * 60), 20, now.minusSeconds(25 * 60), now.plusSeconds(65 * 60), "open",
            ServerStatus("scheduled", "Planifiée"), "Clinique de la Madeleine", "Dr Mamadou Sarr", "Suivi tension artérielle", null,
            "https://assurplus.mcedge.sn/visio/demo",
        ),
        Teleconsultation(
            "tlc_2", "TLC-2PC7LE", now.minusSeconds(9 * 86_400), 30, now.minusSeconds(9 * 86_400 + 1_800), now.minusSeconds(9 * 86_400 - 3_600), "closed",
            ServerStatus("completed", "Terminée"), "Cabinet médical Mermoz", "Dr Aïssatou Ba", null, "Téléconsultation terminée.", null,
        ),
    )

    /** Scripted answers standing in for the server-side model (the mock flavor has no network). */
    internal fun cannedAnswer(question: String): String {
        val text = java.text.Normalizer.normalize(question.lowercase(), java.text.Normalizer.Form.NFD).replace(Regex("\\p{M}+"), "")
        return when {
            listOf("sinistre", "claim", "rembours").any { it in text } ->
                "Ouvrez l'onglet Sinistres puis « Nouveau sinistre » : choisissez le type de soin, photographiez la facture, vérifiez les montants et envoyez. Vous suivez ensuite le traitement dans le détail du sinistre."
            listOf("carte", "card", "qr").any { it in text } ->
                "Présentez le QR code de l'onglet Carte chez un prestataire du réseau. Il se renouvelle automatiquement toutes les minutes."
            listOf("taux", "couverture", "coverage", "plafond").any { it in text } ->
                "Vos taux et plafonds sont détaillés dans Accueil > Mon contrat. Votre gestionnaire peut préciser un cas particulier."
            else -> "Je peux vous aider à utiliser l'application et à comprendre votre couverture. Pour une question sur un dossier précis, contactez votre gestionnaire."
        }
    }

    /** `["claims", "clm_1", "ocr"]` → (`"claims/:id/ocr"`, `["clm_1"]`). */
    private fun template(parts: List<String>): Pair<String, List<String>> {
        val ids = mutableListOf<String>()
        val template = parts.joinToString("/") { part -> if (part in staticSegments) part else { ids += part; ":id" } }
        return template to ids
    }

    // Routing

    private fun route(method: String, parts: List<String>, query: Map<String, String>, request: HttpRequest): Reply {
        if (parts.firstOrNull() == "auth") return routeAuth(method, parts.drop(1).joinToString("/"), request)
        if (method == "GET" && parts.firstOrNull() == "legal") return json(catalog.legal)
        // Public catalogue of the online subscription (§5.2, §5.3).
        if (method == "GET" && parts == listOf("products")) return json(engine.products())
        if (method == "GET" && parts == listOf("subscription", "questionnaire")) return json(engine.questionnaire)

        val userId = authenticate(request)
        val (path, ids) = template(parts)
        return when ("$method $path") {
            "GET me" -> json(account(userId).me)
            "PATCH me" -> {
                val update = body<MeUpdate>(request)
                mutateAccount(userId) {
                    var me = it.me
                    update.email?.let { e -> me = me.copy(email = e.ifEmpty { null }) }
                    update.address?.let { a -> me = me.copy(address = a) }
                    update.city?.let { c -> me = me.copy(city = c) }
                    update.preferredLanguage?.let { l -> me = me.copy(preferredLanguage = l) }
                    it.me = me
                }
                json(account(userId).me)
            }
            "PUT me/photo" -> json(account(userId).me)
            "POST me/password" -> {
                val change = body<PasswordChangeRequest>(request)
                if (account(userId).password != change.currentPassword) {
                    throw Failure(422, "invalid_password", "Le mot de passe actuel est incorrect.", mapOf("currentPassword" to "Mot de passe incorrect."))
                }
                mutateAccount(userId) { it.password = change.newPassword }
                empty
            }
            "GET me/notification-preferences" -> json(household(userId).preferences)
            "PUT me/notification-preferences" -> {
                val prefs = body<NotificationPreferences>(request)
                household(userId).preferences = prefs
                json(prefs)
            }
            "POST me/deletion-request" -> json(ServerStatus("requested", "Demande enregistrée — traitement sous 30 jours"))
            "GET me/dashboard" -> json(dashboard(userId))
            "GET me/card" -> json(card(userId))
            "GET me/card/qr-token" -> {
                val token = "AP1." + UUID.randomUUID().toString().replace("-", "").lowercase() + ".sig"
                json(QRToken(token, Instant.now().plusSeconds(qrLifetimeSeconds)))
            }
            "GET me/card/google-wallet" -> json(WalletLink("https://pay.google.com/gp/v/save/mock-${query["beneficiaryId"]}"))

            "GET health-questionnaire" -> json(catalog.questionnaire)
            // Legacy instant subscription: an application must now be approved by staff before any contract.
            "POST quotes", "POST policies" -> throw Failure(410, "app_update_required", "Mettez à jour l'application pour souscrire.")
            "GET subscription/application" -> json(ApplicationEnvelope((currentApplication(userId) ?: cancelledAwaitingRefund(userId))?.let { reviewIfDue(it); applicationJson(it) }))
            "PUT subscription/application" -> json(saveApplication(userId, body(request)))
            "POST subscription/application/documents" -> json(addApplicationDocument(userId, body(request)), 201)
            "DELETE subscription/application/documents/:id" -> {
                val record = editableApplication(userId)
                if (!record.documents.removeAll { it.id == ids[0] }) throw notFound
                empty
            }
            "POST subscription/application/submit" -> json(submitApplication(userId, body(request)))
            "POST subscription/application/cancel" -> json(cancelApplication(userId))
            "GET policies/:id/invoice.pdf" -> {
                val record = applications.firstOrNull { it.userId == userId && it.policy?.id == ids[0] && it.invoiceNumber != null }
                    ?: throw Failure(404, "not_found", "La facture est disponible après le paiement.")
                Reply(body = invoicePDF(record), contentType = "application/pdf")
            }
            "GET policies/:id" -> json(household(userId).policy ?: throw notFound)
            "GET policies/:id/conditions.pdf" -> {
                val policy = household(userId).policy ?: throw notFound
                Reply(body = conditionsPDF(policy), contentType = "application/pdf")
            }
            "POST policies/:id/termination-requests" -> json(ServerStatus("requested", "Demande de résiliation envoyée"), 201)

            "GET dependents" -> json(household(userId).dependents)
            "POST dependents/requests" -> {
                val add = body<DependentAddRequest>(request)
                val pending = DependentRequest(
                    nextId("dreq"), DependentRequest.Kind.add, "${add.firstName} ${add.lastName}",
                    ServerStatus("pending", "En attente de validation"), Instant.now(),
                    "Votre gestionnaire vérifiera les pièces justificatives.",
                )
                val h = household(userId)
                h.dependents = h.dependents.copy(requests = listOf(pending) + h.dependents.requests, canRequestChanges = true)
                json(pending, 201)
            }
            "DELETE dependents/:id" -> {
                val id = ids[0]
                val removal = body<DependentRemoveRequest>(request)
                val h = household(userId)
                val dependent = h.dependents.dependents.firstOrNull { it.id == id } ?: throw notFound
                val pending = DependentRequest(
                    nextId("dreq"), DependentRequest.Kind.remove, dependent.fullName,
                    ServerStatus("pending", "En attente de validation"), Instant.now(), removal.reason,
                )
                h.dependents = h.dependents.copy(requests = listOf(pending) + h.dependents.requests, canRequestChanges = true)
                json(pending, 202)
            }

            "GET payment-methods" -> json(catalog.paymentMethods)
            "POST payments" -> json(createPayment(userId, body(request)), 201)
            "GET payments" -> json(household(userId).payments.toList())
            "GET payments/:id" -> json(pollPayment(userId, ids[0]))

            "GET claim-types" -> json(catalog.claimTypes)
            "GET claims" -> json(visibleClaims(userId).map(::summary))
            "POST claims" -> json(createClaim(userId, body(request)), 201)
            "GET claims/:id" -> json(pollClaim(userId, ids[0]))
            "PATCH claims/:id" -> json(updateClaim(userId, ids[0], body(request)))
            "POST claims/:id/documents" -> json(attachDocument(userId, ids[0], body(request)), 201)
            "GET claims/:id/ocr" -> json(pollOCR(ids[0]))
            "POST claims/:id/submit" -> json(submitClaim(userId, ids[0]))

            "GET vault/documents" -> {
                val docs = household(userId).vault
                json(query["category"]?.let { c -> docs.filter { it.category.raw == c } } ?: docs.toList())
            }
            "POST vault/documents" -> {
                val create = body<VaultDocumentCreate>(request)
                val upload = uploads[create.uploadId] ?: throw Failure(422, "upload_missing", "Fichier introuvable, veuillez réessayer.")
                val doc = VaultDocument(
                    nextId("vlt"), create.category, create.title, "document.jpg", "image/jpeg", upload.first,
                    Instant.now(), account(userId).me.fullName,
                )
                household(userId).vault.add(0, doc)
                json(doc, 201)
            }
            "GET vault/documents/:id/file" -> {
                val doc = household(userId).vault.firstOrNull { it.id == ids[0] } ?: throw notFound
                Reply(body = MockDocuments.pdf(doc.title, listOf(doc.category.label, DateText.day(doc.createdAt))), contentType = "application/pdf")
            }
            "DELETE vault/documents/:id" -> {
                household(userId).vault.removeAll { it.id == ids[0] }
                empty
            }

            "GET providers" -> json(ProvidersResponse(searchProviders(query)))
            "GET providers/network.pdf" -> {
                val list = searchProviders(query).map { "${it.name} — ${it.type.label} — ${it.address}, ${it.city} — ${it.phone ?: ""}" }
                Reply(body = MockDocuments.pdf("Réseau de soins conventionné", list), contentType = "application/pdf")
            }

            "GET notifications" -> {
                val list = household(userId).notifications.toList()
                json(NotificationsResponse(list, list.count { !it.read }))
            }
            "POST notifications/read-all" -> {
                val h = household(userId)
                h.notifications = h.notifications.map { it.copy(read = true) }.toMutableList()
                empty
            }
            "POST notifications/:id/read" -> {
                val h = household(userId)
                h.notifications = h.notifications.map { if (it.id == ids[0]) it.copy(read = true) else it }.toMutableList()
                empty
            }
            "POST devices" -> empty

            "GET prescriptions" -> json(PrescriptionsResponse(samplePrescriptions))
            "GET teleconsultations" -> json(TeleconsultationsResponse(sampleTeleconsultations()))

            "POST feedback" -> {
                val feedback = body<FeedbackRequest>(request)
                if (feedback.message.trim().length < 5) {
                    val message = "Décrivez votre message en quelques mots."
                    throw Failure(422, "invalid_feedback", message, mapOf("message" to message))
                }
                json(FeedbackReceipt(nextId("fbk"), ServerStatus("received", "Reçu"), Instant.now()), 201)
            }
            "GET assistant" -> json(
                AssistantInfo(
                    available = true,
                    suggestions = listOf("Comment déclarer un sinistre ?", "Comment utiliser ma carte chez un prestataire ?", "Quels sont mes taux de couverture ?"),
                    disclaimer = "Réponses générées par une IA : elles peuvent contenir des erreurs et ne remplacent ni votre gestionnaire ni un avis médical.",
                )
            )
            "POST assistant/messages" -> {
                val question = body<AssistantRequest>(request).messages.lastOrNull()?.takeIf { it.role == AssistantMessage.Role.user }
                    ?: throw Failure(422, "invalid_message", "Écrivez votre question.")
                json(AssistantReply(AssistantMessage(AssistantMessage.Role.assistant, cannedAnswer(question.content))))
            }

            "POST uploads" -> {
                val create = body<UploadCreateRequest>(request)
                if (create.size > 15_000_000) throw Failure(413, "too_large", "Le fichier dépasse 15 Mo.")
                val id = nextId("upl")
                uploads[id] = create.size to java.io.ByteArrayOutputStream()
                uploadNames[id] = create.fileName
                json(UploadSession(id, 256 * 1024, 0), 201)
            }
            "GET uploads/:id" -> {
                val upload = uploads[ids[0]] ?: throw notFound
                json(UploadSession(ids[0], 256 * 1024, upload.second.size().toLong()))
            }
            "PATCH uploads/:id" -> {
                val upload = uploads[ids[0]] ?: throw notFound
                val offset = request.headers["Upload-Offset"]?.toLongOrNull() ?: -1
                if (offset != upload.second.size().toLong()) throw Failure(409, "offset_mismatch", "Reprise du téléversement…")
                upload.second.write(request.body ?: ByteArray(0))
                json(UploadSession(ids[0], 256 * 1024, upload.second.size().toLong()))
            }
            else -> throw notFound
        }
    }

    // Auth

    private fun routeAuth(method: String, path: String, request: HttpRequest): Reply = when ("$method $path") {
        "POST otp/send" -> {
            val send = body<OTPSendRequest>(request)
            val phone = PhoneNumber.e164(send.phone)
                ?: throw Failure(422, "invalid_phone", "Numéro de téléphone invalide.", mapOf("phone" to "Numéro sénégalais à 9 chiffres attendu."))
            val exists = accounts.values.any { it.me.phone == phone }
            if (send.purpose == OTPPurpose.register && exists) throw Failure(409, "phone_taken", "Un compte existe déjà avec ce numéro. Connectez-vous.")
            if (send.purpose != OTPPurpose.register && !exists) throw Failure(404, "unknown_phone", "Aucun compte n'est associé à ce numéro.")
            val id = nextId("otp")
            otpRequests[id] = phone to send.purpose
            val digits = PhoneNumber.nationalDigits(phone).orEmpty()
            json(OTPChallenge(id, 300, 30, "+221 ${digits.take(2)} *** ** ${digits.takeLast(2)}"))
        }
        "POST otp/verify" -> {
            val verify = body<OTPVerifyRequest>(request)
            val otp = otpRequests[verify.otpRequestId] ?: throw Failure(410, "otp_expired", "Ce code a expiré. Demandez-en un nouveau.")
            if (verify.code != OTP_CODE) throw Failure(422, "otp_invalid", "Code incorrect.", mapOf("code" to "Code incorrect."))
            val token = "ver_" + UUID.randomUUID()
            verifications[token] = otp.first
            json(OTPVerification(token))
        }
        "POST login" -> {
            val login = body<LoginRequest>(request)
            val raw = (login.phone ?: login.identifier ?: "").trim()
            val phone = PhoneNumber.e164(raw) ?: raw
            val match = if (login.verificationToken != null) {
                if (verifications[login.verificationToken] == phone) accounts.values.firstOrNull { it.me.phone == phone } else null
            } else {
                // Phone number, or the e-mail address of an online applicant (case-insensitive).
                accounts.values.firstOrNull {
                    (it.me.phone == phone || (raw.contains("@") && it.me.email.equals(raw, ignoreCase = true))) && it.password == login.password
                }
            } ?: throw Failure(401, "invalid_credentials", "Identifiant ou mot de passe incorrect.")
            json(issueTokens(match))
        }
        "POST register" -> {
            // DESIGN §5.1: no SMS verification; the applicant logs in with the e-mail (or phone) and password.
            val register = body<RegisterRequest>(request)
            val email = register.email.trim().lowercase()
            val fields = mutableMapOf<String, String>()
            if (register.firstName.isBlank()) fields["firstName"] = "Prénom obligatoire."
            if (register.lastName.isBlank()) fields["lastName"] = "Nom obligatoire."
            if (!email.contains("@") || !email.substringAfter("@").contains(".")) fields["email"] = "Adresse e-mail invalide."
            val phone = PhoneNumber.e164(register.phone)
            if (phone == null) fields["phone"] = "Numéro sénégalais à 9 chiffres attendu."
            if (register.password.length < 8) fields["password"] = "8 caractères minimum."
            if (register.birthDate > LocalDay.today()) fields["birthDate"] = "Date de naissance invalide."
            if (fields.isNotEmpty()) throw Failure(422, "invalid_request", "Vérifiez les informations saisies.", fields)
            if (accounts.values.any { it.me.email.equals(email, ignoreCase = true) }) {
                throw Failure(409, "email_taken", "Un compte existe déjà avec cette adresse e-mail. Connectez-vous.")
            }
            val userId = nextId("usr")
            val householdId = nextId("hh")
            households[householdId] = Household(
                null, null, MemberCard(emptyList()), DependentsResponse(emptyList(), emptyList(), false, null),
                mutableListOf(), mutableListOf(), mutableListOf(),
                mutableListOf(
                    AppNotification(
                        nextId("ntf"), "welcome", "Bienvenue sur ASSUR+", "Votre compte est créé. Complétez votre demande de souscription.",
                        Instant.now(), false, DeepLinkTarget(DeepLinkTarget.Kind.subscription),
                    )
                ),
                catalog.notificationPreferences,
            )
            val me = Me(
                id = userId, firstName = register.firstName.trim(), lastName = register.lastName.trim(), phone = phone!!, email = email,
                birthDate = register.birthDate, gender = register.gender, address = register.address, city = register.city,
                role = AccountRole.principal, permissions = applicantPermissions, memberNumber = null,
                hasActivePolicy = false, preferredLanguage = "fr",
            )
            val account = Account(me, register.password, householdId, nextId("ben"))
            accounts[userId] = account
            json(issueTokens(account), 201)
        }
        "POST refresh" -> {
            val refresh = body<Map<String, String>>(request)
            val token = refresh["refreshToken"]
            val userId = token?.let { refreshTokens.remove(it) }
            val account = userId?.let { accounts[it] } ?: throw Failure(401, "invalid_refresh", "Session expirée.")
            json(issueTokens(account).tokens)
        }
        "POST logout" -> empty
        "POST password/reset" -> {
            val reset = body<PasswordResetRequest>(request)
            val phone = verifications.remove(reset.verificationToken)
            val userId = accounts.entries.firstOrNull { it.value.me.phone == phone }?.key
                ?: throw Failure(422, "verification_required", "Vérification expirée, recommencez.")
            accounts[userId]?.password = reset.newPassword
            empty
        }
        else -> throw notFound
    }

    private fun issueTokens(account: Account): AuthResponse {
        val access = "acc_" + UUID.randomUUID()
        val refresh = "ref_" + UUID.randomUUID()
        accessTokens[access] = account.me.id
        refreshTokens[refresh] = account.me.id
        return AuthResponse(AuthTokens(access, refresh, 900), account.me)
    }

    private fun authenticate(request: HttpRequest): String {
        val header = request.headers["Authorization"].orEmpty()
        return header.removePrefix("Bearer ").takeIf { header.startsWith("Bearer ") }?.let { accessTokens[it] }
            ?: throw Failure(401, "unauthorized", "Authentification requise.")
    }

    // State helpers

    private fun account(userId: String) = accounts[userId] ?: throw notFound
    private fun household(userId: String) = households[account(userId).householdId] ?: throw notFound
    private fun mutateAccount(userId: String, change: (Account) -> Unit) = change(account(userId))
    private fun isPrincipal(userId: String) = accounts[userId]?.me?.role == AccountRole.principal

    /** An applicant (no contract yet) may only subscribe, pay and edit the profile (§5.1). */
    private val applicantPermissions = listOf(
        Permission.subscriptionCreate, Permission.paymentsCreate, Permission.paymentsView, Permission.profileEdit,
    ).map { it.raw }

    /**
     * An online member once the contract is active: the server's member set (`subPermissions`), without
     * `subscription.create`, `payments.create`, `policy.manage` or `family.manage`.
     */
    private val onlineMemberPermissions = listOf(
        Permission.policyView, Permission.cardView, Permission.claimsView, Permission.claimsCreate, Permission.familyView,
        Permission.vaultView, Permission.vaultManage, Permission.paymentsView, Permission.profileEdit,
    ).map { it.raw }

    // Dashboard & card

    private fun dashboard(userId: String): Dashboard {
        val account = account(userId)
        val household = household(userId)
        val claims = visibleClaims(userId)
        val alerts = mutableListOf<Message>()
        if (household.policy == null && currentApplication(userId) == null) {
            alerts += Message(Message.Level.info, "Vous n'avez pas encore de contrat actif. Souscrivez en ligne.")
        }
        if (claims.any { it.status == ClaimStatus.documentsRequested }) alerts += Message(Message.Level.warning, "Un document complémentaire est demandé pour l'un de vos sinistres.")
        val dependents = if (isPrincipal(userId)) household.dependents.dependents.map { DependentSummary(it.id, it.fullName, it.relationLabel, it.status) } else emptyList()
        val limits = if (isPrincipal(userId)) household.limits
        else household.dependents.dependents.firstOrNull { it.id == account.beneficiaryId }?.limits ?: household.limits
        return Dashboard(
            account.me.fullName, account.me.memberNumber, household.policy?.summary, limits, dependents,
            claims.take(3).map(::summary), household.notifications.count { !it.read }, alerts,
        )
    }

    private fun card(userId: String): MemberCard {
        val account = account(userId)
        val card = household(userId).card
        if (isPrincipal(userId)) return card
        return MemberCard(card.beneficiaries.filter { it.id == account.beneficiaryId })
    }

    // Online subscription (DESIGN §1, §5) — the in-process engine stands in for the server; mock auto-approval

    private fun statusLabel(code: String) = when (code) {
        Application.Status.draft -> "Brouillon"
        Application.Status.submitted -> "Envoyée — en cours d'étude"
        Application.Status.infoRequested -> "Informations demandées"
        Application.Status.approved -> "Acceptée — en attente de paiement"
        Application.Status.active -> "Contrat actif"
        Application.Status.rejected -> "Refusée"
        Application.Status.cancelled -> "Annulée"
        else -> code
    }

    /** Latest non-cancelled application of the user. */
    private fun currentApplication(userId: String): ApplicationRecord? =
        applications.lastOrNull { it.userId == userId && it.status != Application.Status.cancelled }

    private fun editableApplication(userId: String): ApplicationRecord {
        val record = currentApplication(userId) ?: throw notFound
        if (record.status != Application.Status.draft && record.status != Application.Status.infoRequested) {
            throw Failure(409, "not_editable", "Cette demande ne peut plus être modifiée.")
        }
        return record
    }

    /** The latest application when it was cancelled after a held payment still to refund (shown with `payment.refund`). */
    private fun cancelledAwaitingRefund(userId: String): ApplicationRecord? =
        applications.lastOrNull { it.userId == userId }?.takeIf { it.status == Application.Status.cancelled && it.refund > 0 && it.refundedAt == null }

    private val underReview = setOf(Application.Status.submitted, Application.Status.infoRequested)

    /** `Application.payment`, as the server's `paymentState()`. */
    private fun paymentJson(record: ApplicationRecord): ApplicationPayment? {
        if (record.status == Application.Status.draft) return null
        val policy = record.policy
        val pendingPolicy = policy?.takeIf { it.status.code == "pending_payment" }
        val payBefore = record.status in underReview && record.provisional != null && record.held == 0L && engine.fixture.settings.payBeforeReview
        val due = when {
            payBefore -> record.provisional!!.amountDue
            pendingPolicy != null && record.status == Application.Status.approved -> pendingPolicy.amountDue
            else -> 0
        }
        val canPay = due > 0
        val heldShown = record.held > 0 && (record.status in underReview || pendingPolicy != null)
        return ApplicationPayment(
            canPayNow = canPay,
            policyId = when {
                record.status in underReview -> record.provisional?.id
                pendingPolicy != null -> pendingPolicy.id
                else -> null
            },
            amountDue = if (canPay) due else 0,
            held = if (heldShown) ApplicationPayment.Held(record.held, record.heldAt) else null,
            topUpDue = if (pendingPolicy != null && record.held > 0) pendingPolicy.amountDue else 0,
            refund = if (record.refund > 0) ApplicationPayment.Refund(
                record.refund,
                if (record.refundedAt != null) ServerStatus("refunded", "Remboursé") else ServerStatus("due", "Remboursement à venir"),
                record.refundedAt,
            ) else null,
        )
    }

    private fun providedDocuments(record: ApplicationRecord) = record.documents.map { it.memberRef to it.kind }.toSet()

    private fun applicationJson(record: ApplicationRecord): Application {
        val formula = engine.formula(record.productId)
        val estimate = record.finalEstimate ?: formula?.let { engine.estimate(it, record.members) }
        val provided = providedDocuments(record)
        val required = record.members.flatMap { member ->
            SubscriptionRules.documentRules(engine.questionnaire, SubscriptionRules.age(member.birthDate)).map { rule ->
                RequiredDocument(member.ref, rule.kind, "${rule.label} — ${member.fullName}", rule.required, (member.ref to rule.kind) in provided)
            }
        }
        val canEdit = record.status == Application.Status.draft || record.status == Application.Status.infoRequested
        val missing = if (canEdit) engine.missing(record.members, record.general, provided) else emptyList()
        return Application(
            id = record.id, number = record.number, status = ServerStatus(record.status, statusLabel(record.status)),
            productId = record.productId, productName = formula?.name, coverageRate = record.coverageRate ?: formula?.coverageRate,
            territoriality = record.territoriality, members = record.members, general = record.general,
            documents = record.documents.toList(), requiredDocuments = required, missing = missing, estimate = estimate,
            canEdit = canEdit, canSubmit = canEdit && missing.isEmpty(), message = record.message,
            submittedAt = record.submittedAt, decidedAt = record.decidedAt, policy = record.policy, payment = paymentJson(record),
        )
    }

    private fun saveApplication(userId: String, update: ApplicationUpdate): Application {
        val formula = engine.formula(update.productId)
            ?: throw Failure(422, "invalid_request", "Formule inconnue.", mapOf("productId" to "Choisissez une formule."))
        val members = update.members
        val dependants = members.count { it.relation != MemberRelation.principal }
        val problem = when {
            members.count { it.relation == MemberRelation.principal } != 1 -> "Un seul assuré principal."
            members.count { it.relation == MemberRelation.spouse } > engine.maxSpouses -> "Au plus ${engine.maxSpouses} conjoint(e)s."
            members.any { it.relation == MemberRelation.unknown } -> "Lien de parenté invalide."
            dependants > formula.maxDependents -> "${formula.maxDependents} ayants droit au maximum pour cette formule."
            members.map { it.ref }.toSet().size != members.size -> "Références de bénéficiaires en double."
            else -> null
        }
        if (problem != null) throw Failure(422, "invalid_request", problem, mapOf("members" to problem))
        val existing = currentApplication(userId)
        val record = if (existing == null || existing.status == Application.Status.rejected) {
            val sequence = applications.size + 12
            ApplicationRecord(
                id = "app_$sequence", number = "DEM-%d-%05d".format(LocalDate.now().year, sequence), userId = userId,
                status = Application.Status.draft, productId = formula.id, coverageRate = null, territoriality = null,
                members = emptyList(), general = emptyList(),
            ).also { applications += it }
        } else {
            editableApplication(userId)
        }
        record.productId = formula.id
        record.coverageRate = update.coverageRate ?: formula.coverageRate
        record.territoriality = update.territoriality ?: formula.territorialities.firstOrNull()?.code
        record.members = members
        record.general = update.general
        // Documents of removed beneficiaries go with them.
        val refs = members.map { it.ref }.toSet()
        record.documents.removeAll { it.memberRef !in refs }
        return applicationJson(record)
    }

    private fun addApplicationDocument(userId: String, create: ApplicationDocumentCreate): ApplicationDocument {
        val record = editableApplication(userId)
        val member = record.members.firstOrNull { it.ref == create.memberRef }
            ?: throw Failure(422, "invalid_request", "Bénéficiaire inconnu.", mapOf("memberRef" to "Bénéficiaire inconnu."))
        if (uploads[create.uploadId] == null) throw Failure(422, "upload_missing", "Fichier introuvable, veuillez réessayer.")
        val rule = engine.questionnaire.documents.firstOrNull { it.kind == create.kind }
            ?: throw Failure(422, "invalid_request", "Type de document inconnu.", mapOf("kind" to "Type de document inconnu."))
        if (create.kind in setOf("photo", "identity", "birth_certificate")) {
            record.documents.removeAll { it.memberRef == member.ref && it.kind == create.kind }
        }
        val document = ApplicationDocument(
            nextId("doc"), member.ref, create.kind, rule.label, uploadNames[create.uploadId] ?: "document.jpg", Instant.now(),
        )
        record.documents += document
        return document
    }

    private fun submitApplication(userId: String, submit: ApplicationSubmit): Application {
        val record = editableApplication(userId)
        if (!submit.acceptedDeclaration || submit.declarationVersion != engine.questionnaire.declaration.version) {
            throw Failure(422, "invalid_request", "Acceptez la déclaration pour envoyer votre demande.", mapOf("acceptedDeclaration" to "Obligatoire."))
        }
        val missing = engine.missing(record.members, record.general, providedDocuments(record))
        if (missing.isNotEmpty()) {
            throw Failure(422, "incomplete", "Votre demande est incomplète.", mapOf("missing" to missing.joinToString("\n")))
        }
        record.status = Application.Status.submitted
        record.submittedAt = Instant.now()
        record.message = null
        record.reviewPending = true
        household(userId).notifications.add(
            0,
            AppNotification(
                nextId("ntf"), "subscription", "Demande reçue",
                "Votre demande ${record.number} a bien été reçue. L'assureur l'étudie et vous informera de sa décision.",
                Instant.now(), false, DeepLinkTarget(DeepLinkTarget.Kind.subscription),
            ),
        )
        // Server (`autoApprove`): no medical review needed → accepted at submission, straight to payment.
        if (engine.fixture.settings.autoApprove) reviewIfDue(record)
        // Under review with `payBeforeReview`: a provisional contract on the estimated total, payable at once (held).
        if (record.status == Application.Status.submitted && engine.fixture.settings.payBeforeReview && record.provisional == null) {
            val total = engine.formula(record.productId)?.let { engine.estimate(it, record.members).totalPremium } ?: 0
            if (total > 0) {
                val sequence = ++counter
                record.provisional = ApplicationPolicy(
                    id = "pol_$sequence", number = "ASP-%d-%06d".format(LocalDate.now().year, sequence), amountDue = total,
                    status = ServerStatus("pending_review", "En attente de la décision"),
                )
            }
        }
        return applicationJson(record)
    }

    /**
     * Mock approval, as the server's `autoApprove`: an application whose decision is `standard` or `surcharge` (no
     * review, nobody refused) is approved at submission; the others stay `submitted` for the insurer. Approval creates
     * the contract `pending_payment` with the final estimate as premium.
     */
    private fun reviewIfDue(record: ApplicationRecord) {
        if (record.status != Application.Status.submitted || !record.reviewPending) return
        record.reviewPending = false
        val formula = engine.formula(record.productId) ?: return
        val estimate = engine.estimate(formula, record.members)
        if (estimate.decision != SubscriptionEngine.Decision.standard && estimate.decision != SubscriptionEngine.Decision.surcharge) return
        approve(record, engine.estimate(formula, record.members, final = true))
    }

    /**
     * Approval (mock auto-approval, or [staffDecision]): contract `pending_payment` on the final premium. A payment held
     * before the decision counts: equal → active at once; lower → balance to pay (top-up); higher → active and the
     * difference is refunded.
     */
    private fun approve(record: ApplicationRecord, final: Estimate) {
        val account = account(record.userId)
        val total = final.totalPremium
        val provisional = record.provisional
        val sequence = if (provisional == null) ++counter else 0
        record.finalEstimate = final
        record.status = Application.Status.approved
        record.decidedAt = Instant.now()
        val balance = maxOf(0, total - record.held)
        record.policy = ApplicationPolicy(
            id = provisional?.id ?: "pol_$sequence", number = provisional?.number ?: "ASP-%d-%06d".format(LocalDate.now().year, sequence),
            amountDue = balance, status = ServerStatus("pending_payment", "En attente de paiement"),
            paymentLinkSentTo = account.me.email?.let(::maskEmail),
        )
        record.message = Message(
            Message.Level.success,
            if (record.held > 0) "Votre demande est acceptée. Réglez le complément de ${Money.format(balance)} pour activer votre contrat."
            else "Votre demande est acceptée. Réglez votre prime pour activer votre contrat.",
        )
        if (record.held > 0 && balance == 0L) {
            if (record.held > total) record.refund = record.held - total
            activateApplication(record.policy!!.id)
            return
        }
        household(record.userId).notifications.add(
            0,
            AppNotification(
                nextId("ntf"), "subscription", "Demande acceptée",
                "Votre demande ${record.number} est acceptée. Réglez ${Money.format(balance)} pour activer votre contrat ${record.policy!!.number}.",
                Instant.now(), false, DeepLinkTarget(DeepLinkTarget.Kind.subscription),
            ),
        )
    }

    /**
     * Stands in for the insurer's decision in the back office (mock flavor and tests): approve, with an optional
     * accepted total (premium changed by staff), or reject.
     */
    fun staffDecision(applicationNumber: String, approve: Boolean, acceptedTotal: Long? = null) {
        val record = applications.firstOrNull { it.number == applicationNumber } ?: return
        if (record.status !in underReview) return
        record.reviewPending = false
        if (approve) {
            val formula = engine.formula(record.productId) ?: return
            val final = engine.estimate(formula, record.members, final = true)
            approve(record, if (acceptedTotal != null) final.copy(totalPremium = acceptedTotal) else final)
        } else {
            record.status = Application.Status.rejected
            record.decidedAt = Instant.now()
            record.message = Message(Message.Level.error, "Votre demande n'a pas été retenue par l'assureur.")
            if (record.held > 0) record.refund = record.held
        }
    }

    /** Staff recorded the refund (made outside the platform). */
    fun staffRefunded(applicationNumber: String) {
        applications.firstOrNull { it.number == applicationNumber && it.refund > 0 }?.refundedAt = Instant.now()
    }

    private fun maskEmail(email: String): String {
        val name = email.substringBefore("@")
        return name.take(1) + "***@" + email.substringAfter("@")
    }

    private fun cancelApplication(userId: String): Application {
        val record = currentApplication(userId) ?: throw notFound
        if (record.status !in setOf(Application.Status.draft, Application.Status.submitted, Application.Status.infoRequested)) {
            throw Failure(409, "not_cancellable", "Cette demande ne peut plus être annulée.")
        }
        record.status = Application.Status.cancelled
        record.reviewPending = false
        if (record.held > 0) record.refund = record.held
        return applicationJson(record)
    }

    /**
     * Payment received: members created with member numbers (principal and dependants), contract active, card for
     * every beneficiary, invoice, in-app notification (the server also e-mails the member and the insurer).
     */
    private fun activateApplication(policyId: String) {
        val record = applications.firstOrNull { it.policy?.id == policyId } ?: return
        val due = record.policy ?: return
        if (due.status.code != "pending_payment") return
        val formula = engine.formula(record.productId) ?: return
        val account = accounts[record.userId] ?: return
        val household = households[account.householdId] ?: return
        val estimate = record.finalEstimate ?: engine.estimate(formula, record.members, final = true)
        val prefix = engine.fixture.settings.memberNumberPrefix
        fun memberNumber(): String {
            memberSequence += 1
            return "$prefix-%06d".format(memberSequence)
        }

        val today = LocalDay.today()
        val end = LocalDay.of(today.date.plusYears(1).minusDays(1))
        val active = ServerStatus("active", "Actif")
        val territory = formula.territorialities.firstOrNull { it.code == record.territoriality }?.label
        val coverage = record.coverageRate ?: formula.coverageRate
        val principal = record.members.first { it.relation == MemberRelation.principal }
        val principalNumber = memberNumber()
        account.me = account.me.copy(
            hasActivePolicy = true, memberNumber = principalNumber, permissions = onlineMemberPermissions,
        )

        val members = mutableListOf(PolicyMember(account.beneficiaryId, principal.fullName, engine.relationLabel(principal.relation), principal.birthDate))
        val beneficiaries = mutableListOf(
            CardBeneficiary(
                account.beneficiaryId, principal.fullName, engine.relationLabel(principal.relation), principalNumber, due.number,
                "Assur Plus", formula.name, coverage, end, null, active, principal.birthDate,
            )
        )
        val dependents = mutableListOf<Dependent>()
        for (member in record.members.filter { it.relation != MemberRelation.principal }) {
            val id = "adh_" + nextId("m").substringAfter("_")
            val relation = if (member.relation == MemberRelation.spouse) Relation.spouse else Relation.child
            val label = engine.relationLabel(member.relation)
            members += PolicyMember(id, member.fullName, label, member.birthDate)
            beneficiaries += CardBeneficiary(
                id, member.fullName, label, memberNumber(), due.number, "Assur Plus", formula.name, coverage, end, null, active, member.birthDate,
            )
            dependents += Dependent(id, member.firstName, member.lastName, relation, label, member.birthDate, active, formula.guarantees.map { it.label })
        }
        val waiting = engine.questionnaire.rules?.waitingPeriods.orEmpty().map {
            "${it.label} : délai d'attente jusqu'au ${DateText.day(LocalDay.of(today.date.plusMonths(it.months.toLong())))}"
        }
        val exclusions = estimate.members.flatMap { member -> member.exclusions.map { "$it — ${member.fullName}" } }
        val summary = PolicySummary(due.id, due.number, "Santé — souscription en ligne", formula.name, today, end, active, coverage, territory)
        household.policy = PolicyDetail(
            summary, "Assur Plus", Money.format(estimate.totalPremium) + " / an", members, formula.guarantees,
            exclusions, waiting, null, RenewalInfo(end, true, null, false, "Contrat annuel à tacite reconduction."), null, null,
        )
        val limit = formula.annualLimit ?: 1_500_000L
        household.limits = Limits(limit, 0, 0, limit)
        household.card = MemberCard(beneficiaries)
        household.dependents = DependentsResponse(dependents, emptyList(), true, null)

        record.status = Application.Status.active
        record.paidAt = today
        record.invoiceNumber = "FAC-%d-%05d".format(today.year, applications.indexOf(record) + 1)
        record.policy = due.copy(status = active, amountDue = estimate.totalPremium)
        record.message = null
        household.notifications.add(
            0,
            AppNotification(
                "ntf_act_$policyId", "contract", "Contrat activé",
                "Votre contrat ${due.number} est actif. N° d'adhérent : $principalNumber. Votre carte et votre facture sont disponibles.",
                Instant.now(), false, DeepLinkTarget(DeepLinkTarget.Kind.card),
            ),
        )
    }

    private fun invoicePDF(record: ApplicationRecord): ByteArray {
        val estimate = record.finalEstimate
        val policy = record.policy
        val lines = mutableListOf(
            "Facture n° ${record.invoiceNumber}",
            "Contrat n° ${policy?.number.orEmpty()}",
            "Demande n° ${record.number}",
            "Payée le ${record.paidAt?.let { DateText.day(it) }.orEmpty()}",
            "",
        )
        estimate?.members?.forEach { lines += "${it.fullName} — ${it.relationLabel} : ${Money.format(it.premium ?: 0)}" }
        estimate?.fees?.forEach { lines += "${it.label} : ${Money.format(it.amount)}" }
        lines += listOf("", "Total payé : ${Money.format(policy?.amountDue ?: 0)}")
        return MockDocuments.pdf("Facture", lines)
    }

    // Payments

    /**
     * Same checks, in the same order, as the server's subCreatePayment: the contract (404), the amount due (409
     * already_paid, also for a payment already held or not payable before the decision), the method, then the phone.
     * A payment still pending for the contract is cancelled by the new one.
     */
    private fun createPayment(userId: String, create: PaymentCreateRequest): Payment {
        val application = applications.firstOrNull { it.userId == userId && it.policy?.id == create.policyId }
        val beforeDecision = applications.firstOrNull { it.userId == userId && it.provisional?.id == create.policyId && it.status in underReview }
        val policy = household(userId).policy
        val (amount, policyNumber) = when {
            beforeDecision != null -> {
                val due = if (engine.fixture.settings.payBeforeReview && beforeDecision.held <= 0) beforeDecision.provisional!!.amountDue else 0L
                due to beforeDecision.provisional!!.number
            }
            application != null -> {
                val due = application.policy!!
                (if (due.status.code == "pending_payment") due.amountDue else 0L) to due.number
            }
            policy != null && policy.summary.id == create.policyId -> 245_000L to policy.summary.number
            else -> throw notFound
        }
        if (amount <= 0) throw Failure(409, "already_paid", "Ce contrat est déjà payé.")
        val method = catalog.paymentMethods.firstOrNull { it.code == create.method } ?: throw Failure(422, "invalid_method", "Moyen de paiement inconnu.", mapOf("method" to "Moyen de paiement inconnu."))
        if (method.requiresPhone && create.phone?.let(PhoneNumber::e164) == null) {
            throw Failure(422, "invalid_phone", "Numéro de téléphone invalide.", mapOf("phone" to "Numéro de téléphone invalide."))
        }
        pendingPaymentPolicy.filterValues { it == create.policyId }.keys.forEach { stale ->
            pendingPaymentPolicy.remove(stale)
            paymentPolls.remove(stale)
            val household = household(userId)
            household.payments = household.payments.map { if (it.id == stale) it.copy(status = ServerStatus("cancelled", "Annulé")) else it }.toMutableList()
        }
        val id = nextId("pay")
        val payment = Payment(
            id, "TX-2026-%07d".format(counter), amount, method.label, ServerStatus("pending", "En attente de validation"), Instant.now(),
            policyNumber,
            when {
                beforeDecision != null -> "Souscription — paiement mis en attente"
                create.purpose == "subscription" -> "Souscription — première cotisation"
                else -> "Cotisation"
            },
            "https://checkout.mock.assurplus.local/$id", if (method.kind == PaymentMethod.Kind.wave) "wave://mock/$id" else null,
        )
        paymentPolls[id] = 0
        household(userId).payments.add(0, payment)
        pendingPaymentPolicy[id] = create.policyId
        return payment
    }

    /** Before the decision: held (application still under review). After approval: the contract is activated once fully paid. */
    private fun paymentReceived(policyId: String, amount: Long) {
        val held = applications.firstOrNull { it.provisional?.id == policyId && it.status in underReview }
        if (held == null) {
            val record = applications.firstOrNull { it.policy?.id == policyId }
            val due = record?.policy
            if (record != null && due != null && record.held > 0 && amount < due.amountDue) {
                record.policy = due.copy(amountDue = due.amountDue - amount)
                return
            }
            activateApplication(policyId)
            return
        }
        held.held = amount
        held.heldAt = Instant.now()
        held.message = Message(
            Message.Level.info,
            "Paiement de ${Money.format(amount)} reçu et mis en attente : votre contrat sera activé dès la décision de l'assureur.",
        )
        household(held.userId).notifications.add(
            0,
            AppNotification(
                nextId("ntf"), "subscription", "Paiement reçu",
                "Paiement de ${Money.format(amount)} reçu et mis en attente : votre contrat sera activé dès la décision de l'assureur.",
                Instant.now(), false, DeepLinkTarget(DeepLinkTarget.Kind.subscription),
            ),
        )
    }

    /** Pending → processing → succeeded after a few polls (simulates the provider webhook). */
    private fun pollPayment(userId: String, id: String): Payment {
        val household = household(userId)
        val payment = household.payments.firstOrNull { it.id == id } ?: throw notFound
        if (payment.isFinal) return payment
        val polls = (paymentPolls[id] ?: 0) + 1
        paymentPolls[id] = polls
        val status = if (polls >= 3) ServerStatus("succeeded", "Réussi") else ServerStatus("processing", "En cours de confirmation")
        val updated = payment.copy(status = status)
        household.payments = household.payments.map { if (it.id == id) updated else it }.toMutableList()
        if (updated.isSuccessful) pendingPaymentPolicy.remove(id)?.let { policyId -> paymentReceived(policyId, updated.amount) }
        return updated
    }

    // Claims

    private fun visibleClaims(userId: String): List<Claim> {
        val claims = household(userId).claims
        if (isPrincipal(userId)) return claims.toList()
        val beneficiaryId = account(userId).beneficiaryId
        return claims.filter { it.beneficiaryId == beneficiaryId }
    }

    private fun summary(claim: Claim) = ClaimSummary(
        claim.id, claim.number, claim.status, claim.typeLabel, claim.beneficiaryName,
        claim.fields.firstOrNull { it.key == "provider" }?.value,
        claim.fields.firstOrNull { it.key == "total" }?.value?.toLongOrNull(),
        claim.createdAt, claim.timeline.lastOrNull()?.date ?: claim.createdAt,
    )

    private fun findClaim(userId: String, id: String) = visibleClaims(userId).firstOrNull { it.id == id } ?: throw notFound

    private fun saveClaim(userId: String, claim: Claim) {
        val claims = household(userId).claims
        val index = claims.indexOfFirst { it.id == claim.id }
        if (index >= 0) claims[index] = claim else claims.add(0, claim)
    }

    private fun createClaim(userId: String, create: ClaimCreateRequest): Claim {
        val type = catalog.claimTypes.firstOrNull { it.code == create.typeCode } ?: throw notFound
        val beneficiary = card(userId).beneficiaries.firstOrNull { it.id == create.beneficiaryId }
            ?: throw Failure(403, "forbidden", "Vous ne pouvez pas déclarer de sinistre pour ce bénéficiaire.")
        val claim = Claim(
            id = nextId("clm"), status = ClaimStatus.draft, typeCode = type.code, typeLabel = type.label,
            beneficiaryId = beneficiary.id, beneficiaryName = beneficiary.fullName, createdAt = Instant.now(),
            timeline = listOf(ClaimEvent(ClaimStatus.draft, Instant.now())),
        )
        saveClaim(userId, claim)
        return claim
    }

    private fun attachDocument(userId: String, claimId: String, attach: ClaimDocumentAttach): ClaimDocument {
        val claim = findClaim(userId, claimId)
        if (uploads[attach.uploadId] == null) throw Failure(422, "upload_missing", "Fichier introuvable, veuillez réessayer.")
        val document = ClaimDocument(nextId("doc"), attach.kind, "justificatif.jpg", Instant.now())
        var requests = claim.documentRequests
        var status = claim.status
        var timeline = claim.timeline
        val index = requests.indexOfFirst { it.id == attach.requestId }
        if (attach.requestId != null && index >= 0) {
            requests = requests.toMutableList().also { it[index] = it[index].copy(fulfilled = true) }
            if (requests.all { it.fulfilled } && status == ClaimStatus.documentsRequested) {
                status = ClaimStatus.inReview
                timeline = timeline + ClaimEvent(ClaimStatus.inReview, Instant.now(), "Pièces reçues, analyse reprise.")
            }
        }
        if (attach.kind == "receipt") ocrPolls[claimId] = 0
        saveClaim(userId, claim.copy(status = status, documents = claim.documents + document, timeline = timeline, documentRequests = requests))
        return document
    }

    private fun pollOCR(claimId: String): OCRResult {
        val polls = (ocrPolls[claimId] ?: 0) + 1
        ocrPolls[claimId] = polls
        if (polls < 3) return OCRResult(OCRResult.State.processing, polls / 3.0, emptyList(), emptyList(), catalog.ocr.reviewThreshold, "Lecture du justificatif…")
        return catalog.ocr
    }

    private fun updateClaim(userId: String, id: String, update: ClaimUpdate): Claim {
        val claim = findClaim(userId, id)
        if (claim.status != ClaimStatus.draft) throw Failure(409, "not_editable", "Ce sinistre ne peut plus être modifié.")
        val template = catalog.ocr.fields
        val fields = update.fields.map { (key, value) ->
            val known = template.firstOrNull { it.key == key }
            OCRField(key, known?.label ?: key, value, known?.confidence)
        }.sortedBy { field -> template.indexOfFirst { it.key == field.key }.let { if (it < 0) 99 else it } }
        val updated = claim.copy(number = null, status = ClaimStatus.draft, submittedAt = null, fields = fields, lines = update.lines, documentRequests = emptyList(), settlement = null, rejectionReason = null)
        saveClaim(userId, updated)
        return updated
    }

    private fun submitClaim(userId: String, id: String): Claim {
        val claim = findClaim(userId, id)
        if (claim.status != ClaimStatus.draft) return claim
        if (claim.documents.isEmpty()) throw Failure(422, "document_required", "Ajoutez au moins un justificatif avant de soumettre.")
        val submitted = claim.copy(
            number = "SIN-2026-%06d".format(counter), status = ClaimStatus.submitted, submittedAt = Instant.now(),
            timeline = claim.timeline + ClaimEvent(ClaimStatus.submitted, Instant.now(), "Déclaration reçue. Vous serez notifié à chaque étape."),
            documentRequests = emptyList(), settlement = null, rejectionReason = null,
        )
        counter += 1
        claimPolls[id] = 0
        saveClaim(userId, submitted)
        household(userId).notifications.add(
            0,
            AppNotification(
                nextId("ntf"), "claim", "Sinistre reçu", "Votre déclaration ${submitted.number.orEmpty()} a bien été reçue.",
                Instant.now(), false, DeepLinkTarget(DeepLinkTarget.Kind.claim, id),
            ),
        )
        return submitted
    }

    /** A freshly submitted claim moves to "En analyse" on a later fetch, so status tracking is visible. */
    private fun pollClaim(userId: String, id: String): Claim {
        val claim = findClaim(userId, id)
        val polls = claimPolls[id]
        if (claim.status != ClaimStatus.submitted || polls == null) return claim
        claimPolls[id] = polls + 1
        if (polls < 1) return claim
        claimPolls.remove(id)
        val reviewed = claim.copy(
            status = ClaimStatus.inReview,
            timeline = claim.timeline + ClaimEvent(ClaimStatus.inReview, Instant.now(), "Votre dossier est en cours d'analyse."),
            documentRequests = emptyList(), settlement = null, rejectionReason = null,
        )
        saveClaim(userId, reviewed)
        return reviewed
    }

    // Providers

    private fun searchProviders(query: Map<String, String>): List<Provider> {
        var list = providers
        query["type"]?.takeIf { it.isNotEmpty() }?.let { type -> list = list.filter { it.type.raw == type } }
        query["q"]?.lowercase()?.takeIf { it.isNotEmpty() }?.let { text ->
            list = list.filter { it.name.lowercase().contains(text) || it.city.lowercase().contains(text) || (it.specialty?.lowercase()?.contains(text) ?: false) }
        }
        val lat = query["lat"]?.toDoubleOrNull()
        val lng = query["lng"]?.toDoubleOrNull()
        if (lat == null || lng == null) return list.sortedBy { it.name }
        val radius = query["radius"]?.toDoubleOrNull()?.times(1000)
        return list.map { p ->
            p.copy(distanceMeters = if (p.latitude != null && p.longitude != null) distance(lat, lng, p.latitude, p.longitude).toInt() else null)
        }.filter { radius == null || (it.distanceMeters ?: 0) <= radius }.sortedBy { it.distanceMeters ?: 0 }
    }

    private fun distance(lat1: Double, lng1: Double, lat2: Double, lng2: Double): Double {
        val r = 6_371_000.0
        val dLat = Math.toRadians(lat2 - lat1)
        val dLng = Math.toRadians(lng2 - lng1)
        val a = sin(dLat / 2) * sin(dLat / 2) + cos(Math.toRadians(lat1)) * cos(Math.toRadians(lat2)) * sin(dLng / 2) * sin(dLng / 2)
        return r * 2 * atan2(sqrt(a), sqrt(1 - a))
    }

    private fun conditionsPDF(policy: PolicyDetail): ByteArray {
        val lines = mutableListOf(
            "Contrat n° ${policy.summary.number}",
            "Assureur : ${policy.insurerName}",
            "Formule : ${policy.summary.formulaName} — couverture ${policy.summary.coverageRate} %",
            "Période : du ${DateText.day(policy.summary.startDate)} au ${DateText.day(policy.summary.endDate)}",
            "",
            "Bénéficiaires :",
        )
        lines += policy.members.map { "• ${it.fullName} — ${it.relationLabel}" }
        lines += listOf("", "Garanties :") + policy.guarantees.map { "• ${it.label} — ${it.limitLabel.orEmpty()}" }
        lines += listOf("", "Exclusions :") + policy.exclusions.map { "• $it" }
        return MockDocuments.pdf("Conditions particulières", lines)
    }
}
