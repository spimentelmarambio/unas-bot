import { Drawer, Button } from './kit';

/** Cajón lateral con barra de acciones estándar (guardar / cancelar / eliminar). */
export default function FormDrawer({ title, subtitle, onClose, onSave, onDelete, saving, canSave = true, children, width = 580, saveLabel = 'Guardar', extra }) {
  return (
    <Drawer
      title={title}
      subtitle={subtitle}
      width={width}
      onClose={onClose}
      footer={(
        <>
          {onDelete ? <Button variant="danger-soft" icon="trash" onClick={onDelete} className="bkp-btn--danger-soft" style={{ marginRight: 'auto' }}>Eliminar</Button> : null}
          {extra || null}
          <Button onClick={onClose}>Cancelar</Button>
          <Button variant="primary" onClick={onSave} loading={saving} disabled={!canSave}>{saveLabel}</Button>
        </>
      )}
    >
      {children}
    </Drawer>
  );
}
