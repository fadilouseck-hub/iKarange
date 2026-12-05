import SwiftUI

// MARK: - Prescriptions

struct PrescriptionsView: View {
    var body: some View {
        WithModel({ env in
            RemoteResource(cache: env.cache, key: .prescriptions) { try await env.api.prescriptions() }
        }) { resource in
            PrescriptionsContent(resource: resource)
        }
        .navigationTitle("Mes ordonnances")
    }
}

private struct PrescriptionsContent: View {
    let resource: RemoteResource<PrescriptionsResponse>

    var body: some View {
        ScrollView {
            LoadableContent(value: resource.value, isLoading: resource.isLoading, error: resource.error, retry: { Task { await resource.load() } }) { response in
                if response.prescriptions.isEmpty {
                    EmptyStateView(
                        title: String(localized: "Aucune ordonnance", bundle: .appLanguage),
                        message: String(localized: "Les ordonnances faites par les prestataires du réseau apparaîtront ici, avec le numéro à présenter à la pharmacie.", bundle: .appLanguage),
                        symbol: "pills")
                } else {
                    LazyVStack(spacing: DS.Spacing.m) {
                        ForEach(response.prescriptions) { PrescriptionCard(prescription: $0) }
                    }
                }
            } placeholder: {
                VStack(spacing: DS.Spacing.m) { SkeletonCard(lines: 3); SkeletonCard(lines: 3) }
            }
            .padding(DS.Spacing.l)
        }
        .screenBackground()
        .refreshable { await resource.refresh() }
        .task { await resource.load() }
    }
}

/// Number to show at the pharmacy, prescriber, medicines with dosage and what is left to collect. No prices.
private struct PrescriptionCard: View {
    let prescription: Prescription
    @State private var copied = false

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.m) {
            HStack(alignment: .top) {
                VStack(alignment: .leading, spacing: DS.Spacing.xxs) {
                    Text("N° à présenter à la pharmacie").font(.caption).foregroundStyle(DS.Palette.textSecondary)
                    HStack(spacing: DS.Spacing.s) {
                        Text(verbatim: prescription.number)
                            .font(.system(.title3, design: .monospaced).weight(.bold))
                            .textSelection(.enabled)
                            .accessibilityIdentifier("prescription.number.\(prescription.id)")
                        Button(action: copyNumber) {
                            Image(systemName: copied ? "checkmark" : "doc.on.doc")
                                .font(.callout.weight(.semibold))
                                .foregroundStyle(copied ? DS.Palette.success : DS.Palette.accent)
                        }
                        .buttonStyle(.plain)
                        .accessibilityLabel(copied ? Text("Numéro copié") : Text("Copier le numéro"))
                        .accessibilityIdentifier("prescription.copy.\(prescription.id)")
                    }
                }
                Spacer()
                StatusBadge(prescription.status)
            }
            VStack(alignment: .leading, spacing: DS.Spacing.xxs) {
                if let provider = prescription.provider { Text(provider).font(.subheadline.weight(.semibold)) }
                if let prescriber = prescription.prescriber { Text(prescriber).font(.callout).foregroundStyle(DS.Palette.textSecondary) }
                if let day = prescription.prescribedOn {
                    Text("Prescrite le \(DateText.day(day))").font(.caption).foregroundStyle(DS.Palette.textSecondary)
                }
                if let day = prescription.expiresOn {
                    Text("Valable jusqu'au \(DateText.day(day))").font(.caption).foregroundStyle(DS.Palette.textSecondary)
                }
            }
            Divider()
            ForEach(prescription.lines) { line in
                VStack(alignment: .leading, spacing: DS.Spacing.xxs) {
                    HStack(alignment: .firstTextBaseline) {
                        Text(line.label).font(.callout.weight(.semibold))
                        Spacer()
                        Text(verbatim: "× \(line.prescribed)").font(.callout.monospacedDigit())
                    }
                    if let dosage = line.dosage { Text(dosage).font(.callout).foregroundStyle(DS.Palette.textSecondary) }
                    if line.dispensed > 0 {
                        Group {
                            if line.remaining > 0 { Text("Délivré : \(line.dispensed) · reste \(line.remaining)") } else { Text("Entièrement délivré") }
                        }
                        .font(.caption).foregroundStyle(line.remaining > 0 ? DS.Palette.warning : DS.Palette.success)
                    }
                }
                .accessibilityElement(children: .combine)
            }
            if let notes = prescription.notes {
                Text(notes).font(.caption).foregroundStyle(DS.Palette.textSecondary)
            }
            ForEach(Array(prescription.dispensings.enumerated()), id: \.offset) { _, dispensing in
                Label {
                    Text(dispensingText(dispensing)).font(.caption)
                } icon: {
                    Image(systemName: "cross.case").foregroundStyle(DS.Palette.accent)
                }
            }
        }
        .card()
    }

    /// The pharmacy needs the number: copy it (the text is also selectable).
    private func copyNumber() {
        UIPasteboard.general.string = prescription.number
        copied = true
        Task {
            try? await Task.sleep(for: .seconds(2))
            copied = false
        }
    }

    private func dispensingText(_ d: Prescription.Dispensing) -> String {
        let pharmacy = d.pharmacy ?? String(localized: "Pharmacie", bundle: .appLanguage)
        guard let date = d.date else { return pharmacy }
        return String(localized: "Délivrée par \(pharmacy) le \(DateText.day(date))", bundle: .appLanguage)
    }
}

// MARK: - Teleconsultations

struct TeleconsultationsView: View {
    var body: some View {
        WithModel({ env in
            RemoteResource(cache: env.cache, key: .teleconsultations) { try await env.api.teleconsultations() }
        }) { resource in
            TeleconsultationsContent(resource: resource)
        }
        .navigationTitle("Mes téléconsultations")
    }
}

private struct TeleconsultationsContent: View {
    let resource: RemoteResource<TeleconsultationsResponse>
    @Environment(\.openURL) private var openURL

    var body: some View {
        ScrollView {
            LoadableContent(value: resource.value, isLoading: resource.isLoading, error: resource.error, retry: { Task { await resource.load() } }) { response in
                if response.teleconsultations.isEmpty {
                    EmptyStateView(
                        title: String(localized: "Aucune téléconsultation", bundle: .appLanguage),
                        message: String(localized: "Quand un prestataire du réseau vous propose une téléconsultation, elle apparaît ici. Vous pourrez la rejoindre à l'heure prévue.", bundle: .appLanguage),
                        symbol: "video")
                } else {
                    LazyVStack(spacing: DS.Spacing.m) {
                        ForEach(response.teleconsultations) { row($0) }
                    }
                }
            } placeholder: {
                VStack(spacing: DS.Spacing.m) { SkeletonCard(lines: 2); SkeletonCard(lines: 2) }
            }
            .padding(DS.Spacing.l)
        }
        .screenBackground()
        .refreshable { await resource.refresh() }
        .task { await resource.load() }
    }

    private func row(_ t: Teleconsultation) -> some View {
        VStack(alignment: .leading, spacing: DS.Spacing.m) {
            HStack(alignment: .top) {
                VStack(alignment: .leading, spacing: DS.Spacing.xxs) {
                    Text(t.scheduledAt.formatted(.dateTime.weekday(.wide).day().month(.wide).hour().minute().locale(AppLanguage.locale)))
                        .font(.headline)
                    Text(verbatim: "\(t.number) · \(t.durationMinutes) min").font(.caption).foregroundStyle(DS.Palette.textSecondary)
                }
                Spacer()
                StatusBadge(t.status)
            }
            if let provider = t.provider { Text(provider).font(.subheadline.weight(.semibold)) }
            if let doctor = t.doctor { Text(doctor).font(.callout).foregroundStyle(DS.Palette.textSecondary) }
            if let reason = t.reason { Text(reason).font(.callout) }
            if let message = t.message { Text(message).font(.caption).foregroundStyle(DS.Palette.textSecondary) }
            // The video call runs in the browser (the same page as the link the provider sends), camera and microphone included.
            if let url = t.joinURL {
                Button { openURL(url) } label: { Label("Rejoindre", systemImage: "video.fill") }
                    .buttonStyle(.primary)
                    .accessibilityIdentifier("teleconsultation.join.\(t.id)")
            }
        }
        .card()
    }
}
