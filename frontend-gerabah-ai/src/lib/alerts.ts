async function loadSweetAlert() {
  const { default: Swal } = await import("sweetalert2");
  return Swal;
}

const customClass = {
  popup: "darno-alert-popup",
  title: "darno-alert-title",
  htmlContainer: "darno-alert-text",
  confirmButton: "darno-alert-confirm",
  cancelButton: "darno-alert-cancel",
};

export async function showSuccess(title: string, text?: string) {
  const Swal = await loadSweetAlert();
  return Swal.fire({
    toast: true,
    position: "top-end",
    icon: "success",
    title,
    text,
    showConfirmButton: false,
    timer: 2600,
    timerProgressBar: true,
    buttonsStyling: false,
    customClass: {
      ...customClass,
      popup: "darno-alert-popup darno-alert-toast",
    },
  });
}

export async function showError(reason: unknown, fallback = "Terjadi kesalahan. Silakan coba lagi.") {
  const message = reason instanceof Error ? reason.message : typeof reason === "string" ? reason : fallback;
  const Swal = await loadSweetAlert();
  return Swal.fire({
    icon: "error",
    title: "Belum berhasil",
    text: message,
    confirmButtonText: "Mengerti",
    buttonsStyling: false,
    customClass,
  });
}

export async function confirmAction({
  title,
  text,
  confirmText = "Ya, lanjutkan",
  cancelText = "Batal",
  danger = false,
}: {
  title: string;
  text: string;
  confirmText?: string;
  cancelText?: string;
  danger?: boolean;
}) {
  const Swal = await loadSweetAlert();
  const result = await Swal.fire({
    icon: "warning",
    title,
    text,
    showCancelButton: true,
    confirmButtonText: confirmText,
    cancelButtonText: cancelText,
    reverseButtons: true,
    focusCancel: true,
    buttonsStyling: false,
    customClass: {
      ...customClass,
      confirmButton: danger ? "darno-alert-confirm darno-alert-confirm-danger" : customClass.confirmButton,
    },
  });

  return result.isConfirmed;
}
