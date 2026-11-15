package sn.assurplus.app.features.subscription

import android.content.Context
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import kotlinx.coroutines.CancellationException
import sn.assurplus.app.app.AppEnvironment
import sn.assurplus.app.app.Documents
import sn.assurplus.app.core.network.APIError
import java.io.File

/** Downloads the invoice of a paid online contract (`GET policies/:id/invoice.pdf`) into protected storage and opens it. */
class InvoiceDownloader(private val env: AppEnvironment) {
    var isDownloading by mutableStateOf(false)
        private set
    var error by mutableStateOf<APIError?>(null)
    private var file: File? = null

    suspend fun open(context: Context, policyId: String, policyNumber: String) {
        file?.takeIf { it.exists() }?.let { Documents.open(context, it); return }
        isDownloading = true
        try {
            val data = env.api.invoicePDF(policyId)
            val saved = Documents.save(data, "Facture-$policyNumber.pdf")
            file = saved
            error = null
            Documents.open(context, saved)
        } catch (e: CancellationException) {
            throw e
        } catch (e: Throwable) {
            error = APIError.wrap(e)
        } finally {
            isDownloading = false
        }
    }
}
