import { useEffect, useState } from "react";
import { apiFetch } from "../../services/api";
import { notifyRestFailure } from "../../utils/restError";
import { useClipboardCopy } from "../../hooks/useClipboardCopy";
import { fieldInputClass } from "../rgpd/ui";

function bootstrapLink() {
	const link = window.AKYOS_UPDATES_BOOTSTRAP?.link;
	return link && typeof link === "object" ? link : {};
}

function TextField({ label, value, onChange, hint, type = "text", readOnly = false }) {
	return (
		<label className="au-field-shell">
			<span className="au-field-label">{label}</span>
			<input
				type={type}
				value={value}
				readOnly={readOnly}
				onChange={(e) => onChange(e.target.value)}
				className={fieldInputClass}
			/>
			{hint ? <p className="au-field-hint">{hint}</p> : null}
		</label>
	);
}

export function useLinkSettings(addToast) {
	const [form, setForm] = useState(bootstrapLink);
	const [busy, setBusy] = useState("");
	// Clé entière : jamais dans la page, demandée au serveur quand l'administrateur clique « Afficher » ou « Copier ».
	const [apiKey, setApiKey] = useState("");
	const { copyText } = useClipboardCopy(
		(msg) => addToast?.(msg, "success"),
		(msg) => addToast?.(msg, "error")
	);

	useEffect(() => {
		let cancelled = false;
		apiFetch({ path: "/akyos-updates/v1/link", method: "GET" })
			.then((data) => {
				if (!cancelled && data?.link) {
					setForm(data.link);
				}
			})
			.catch(() => {});
		return () => {
			cancelled = true;
		};
	}, []);

	const save = async ({ register = false, regenerateApiKey = false } = {}) => {
		setBusy(register ? "link" : regenerateApiKey ? "regen" : "save");
		try {
			const data = await apiFetch({
				path: "/akyos-updates/v1/link",
				method: "POST",
				data: {
					pairing_key: form.pairing_key || "",
					register,
					regenerate_api_key: regenerateApiKey,
				},
			});
			if (data?.link) {
				setForm(data.link);
			}
			if (regenerateApiKey) {
				setApiKey("");
			}
			if (data?.registration?.message) {
				addToast?.(data.registration.message, data.registration.success ? "success" : "error");
			} else if (!regenerateApiKey) {
				addToast?.("Réglages enregistrés.", "success");
			} else {
				addToast?.("Clé API régénérée.", "success");
			}
		} catch (error) {
			notifyRestFailure("Connexion MAW", error, addToast);
		} finally {
			setBusy("");
		}
	};

	const revealApiKey = async () => {
		if (apiKey) {
			return apiKey;
		}
		try {
			const data = await apiFetch({ path: "/akyos-updates/v1/link/api-key", method: "POST" });
			setApiKey(data?.api_key || "");
			return data?.api_key || "";
		} catch (error) {
			notifyRestFailure("Clé API", error, addToast);
			return "";
		}
	};

	return { form, setForm, busy, save, copyText, apiKey, setApiKey, revealApiKey };
}

export function LinkSettingsForm({ form, setForm, busy, save, copyText, apiKey = "", setApiKey, revealApiKey }) {
	const secondaryButton =
		"inline-flex min-h-10 shrink-0 items-center justify-center rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm transition hover:border-[rgb(var(--au-primary-rgb)/0.3)] disabled:opacity-60";
	return (
		<div className="grid gap-4">
			<TextField
				label="Clé de liaison MAW"
				value={form.pairing_key || ""}
				onChange={(v) => setForm((prev) => ({ ...prev, pairing_key: v }))}
				hint="Clé fournie par MAW lors de l'ajout du site dans votre parc."
			/>

			<div className="rounded-xl border border-slate-200 bg-slate-50/80 p-4">
				<div className="mb-3 flex flex-wrap items-end justify-between gap-3">
					<div className="min-w-0 flex-1">
						<TextField
							label="Clé API du site"
							value={apiKey || form.api_key_preview || ""}
							readOnly
							onChange={() => {}}
							hint="À renseigner côté MAW si la liaison automatique échoue. Authentifie les appels distants. Masquée tant que vous ne l'affichez pas."
						/>
					</div>
					<button
						type="button"
						className={secondaryButton}
						disabled={!form.api_key_preview || busy !== ""}
						onClick={() => (apiKey ? setApiKey("") : revealApiKey())}
					>
						{apiKey ? "Masquer" : "Afficher"}
					</button>
					<button
						type="button"
						className={secondaryButton}
						disabled={!form.api_key_preview || busy !== ""}
						onClick={async () => {
							const key = await revealApiKey();
							if (key) {
								copyText(key, "Clé API copiée.");
							}
						}}
					>
						Copier
					</button>
				</div>
			</div>

			{form.link_error ? (
				<p className="m-0 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{form.link_error}</p>
			) : null}

			<div className="flex flex-wrap gap-2">
				<button
					type="button"
					disabled={busy !== ""}
					onClick={() => save({ register: true })}
					className="inline-flex min-h-11 items-center justify-center rounded-xl bg-[var(--au-primary)] px-5 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-[var(--au-primary-hover)] disabled:opacity-60"
				>
					{busy === "link" ? "Liaison…" : "Enregistrer et lier à MAW"}
				</button>
				<button
					type="button"
					disabled={busy !== ""}
					onClick={() => save({ regenerateApiKey: true })}
					className="inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-200 bg-white px-5 py-2 text-sm font-semibold text-slate-900 shadow-sm transition hover:border-[rgb(var(--au-primary-rgb)/0.3)] disabled:opacity-60"
				>
					{busy === "regen" ? "Régénération…" : "Régénérer la clé API"}
				</button>
			</div>
		</div>
	);
}
