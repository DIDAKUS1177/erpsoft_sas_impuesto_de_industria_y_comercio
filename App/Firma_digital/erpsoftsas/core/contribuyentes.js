/*    METDOS DEL MODULO DE DEPENDENCIA    */

var enable = true;
var idRol = localStorage.getItem('id_Rol');

class Contribuyentes {

    constructor() {
        this._turno = 0;      // número de la última búsqueda pedida
        this._espera = null;  // pausa mientras la persona sigue escribiendo
    }

    /**
     * crearUsuario: Método para abrir modal de creación de Contribuyentes.
     */
    async crearContribuyentes() {

        // Resetear estado visual
        $("#ind_IdTipoDocumento").prop("disabled", false);
        $("#ind_DV").closest(".col-md-2").hide();
        $("#ind_DV").prop("required", false);
        $("#ind_PrimerApellido").closest(".col-md-6").show();
        $("#ind_SegundoApellido").closest(".col-md-6").show();

        $("#ind_PrimerNombre").closest(".form-group")
            .find("label")
            .text("* Primer Nombre");

        //Parametro: 27 (2= Modulo Usuario, 7:Permiso Crear Usuario)
        var permiso = await _permisos.getPermisos(idRol, 1639);

        if (permiso.ok != 1) {
            swal({
                type: 'warning',
                title: 'Error de privilegios',
                text: 'Usted no tiene los privilegios para realizar esta acción,' +
                    'para obtenerlos comuniquese con el admininstrador del sistema',
            });
        } else {
            $("#formCrearContribuyentes").trigger("reset");
            $("#btnCrearContribuyentes").empty();
            $("#btnCrearContribuyentes").append(
                '<span class="ti-plus"></span>' +
                ' Crear'
            );
            $("#formCrearContribuyentes").attr('action', 'javascript:contribuyentes.postContribuyentes()');
            $('#modal-Contribuyentes').modal({backdrop: 'static', keyboard: false})
            $("#modal-Contribuyentes").modal('show');

            

            setTimeout(function(){

                if ($.fn.select2 && $('#ind_IdCiudad').hasClass("select2-hidden-accessible")) {
                    $('#ind_IdCiudad').select2('destroy');
                }

                $('#ind_IdCiudad').select2({
                    dropdownParent: $('#modal-Contribuyentes'),
                    placeholder: "Buscar ciudad...",
                    width: '100%'
                });

            }, 200);

        }
    }

    /**
     * draw_table_documents: Método para pintar la tabla 
     * de Contribuyentes 
     * @param type $arrFilter: Listado de objetos Contribuyentes
     */
    draw_table_documents(arrFilter) {
        
        $("#contribuyentesRegistrados").DataTable().destroy();
        $("#bodyContribuyentesRegistrados").empty();
        for (let dep of arrFilter) {
            // Sin "Inactivar" (cliente, 2026-09-29): no bloqueaba nada -ind_Estado
            // no lo lee nadie- y el cese del contribuyente se registra en el RIT.

            // Nombre para mostrar: en persona juridica el apellido va vacio y la
            // razon social esta en ind_PrimerNombre, asi que el trim lo resuelve.
            var nombre = ((dep.ind_PrimerNombre || '') + ' ' + (dep.ind_PrimerApellido || '')).trim();

                // esc(): un nombre con "&" o "<" se veía cortado o roto, y un
                // apellido vacío (NULL) salía escrito como "null".
                $('#bodyContribuyentesRegistrados').append(
                    '<tr>' +
                    '<td>' +
                    contribuyentes.esc(dep.ind_NumeroIdentificacion) +
                    '</td>' +
                    '<td>' +
                    contribuyentes.esc(dep.ind_PrimerNombre) +
                    // Con cese de actividades registrado en el RIT (2026-11-20).
                    (Number(dep.inactivo) === 1
                        ? ' <span class="badge" title="Cese de actividades registrado en el RIT" style="background:#b03535;color:#fff;font-weight:600;margin-left:6px;">Inactivo</span>'
                        : '') +
                    '</td>' +
                    '<td>' +
                    contribuyentes.esc(dep.ind_PrimerApellido) +
                    '</td>' +
                    '<td>' +
                    contribuyentes.esc(dep.ind_Direccion) +
                    '</td>' +
                    
                    // Acciones como tarjetas (icono + nombre), las mismas de los
                    // listados de ICA y retención (.acc-card en dist/menu.php). El
                    // "Gestionar" con btn-sm quedaba recortado: menu.php vuelve todo
                    // .btn-sm de una tabla un cuadrado de 32px.
                    '<td align="center"><div class="acc-cards">' +
                    // Acción principal: gestionar (trabajar como este contribuyente).
                    // Datos por data-* para no romper el JS con nombres que traigan comillas.
                    // Cada tarjeta, solo con su interruptor del panel de Roles.
                    ((typeof erpPuede !== 'function' || erpPuede('alcaldia.contribuyentes.gestionar'))
                    ? '<button type="button" class="acc-card acc-primary js-gestionar" title="Trabajar como este contribuyente" ' +
                        'data-id="' + dep.ind_Id + '" ' +
                        'data-doc="' + contribuyentes.esc(dep.ind_NumeroIdentificacion) + '" ' +
                        'data-nombre="' + contribuyentes.esc(nombre) + '">' +
                      '<i class="fa fa-briefcase"></i><span class="acc-lbl">Gestionar</span>' +
                      '</button>'
                    : '') +

                    ((typeof erpPuede !== 'function' || erpPuede('alcaldia.contribuyentes.editar'))
                    ? '<button type="button" class="acc-card acc-warning" title="Editar datos básicos" onclick="contribuyentes.getContribuyentesById(' + dep.ind_Id + ')">' +
                      '<i class="fa fa-pencil"></i><span class="acc-lbl">Editar</span>' +
                      '</button>'
                    : '') +
                    // Para una inscripción con el documento equivocado (2026-12-22).
                    ((typeof erpPuede === 'function' && erpPuede('alcaldia.contribuyentes.eliminar'))
                    ? '<button type="button" class="acc-card acc-danger" title="Eliminar un contribuyente creado por error" onclick="contribuyentes.eliminar(' + dep.ind_Id + ')">' +
                      '<i class="fa fa-trash"></i><span class="acc-lbl">Eliminar</span>' +
                      '</button>'
                    : '') +
                    // Sin ninguna, la columna no queda vacia.
                    ((typeof erpPuede === 'function' && !erpPuede('alcaldia.contribuyentes.gestionar alcaldia.contribuyentes.editar alcaldia.contribuyentes.eliminar'))
                    ? '<span class="text-muted small">Solo consulta</span>'
                    : '') +
                    '</div></td>' +
                    '</tr>'
                );
            
        }
        contribuyentes.init_table();
    }

    /**
     * init_table: Método para asignar la
     * propiedad DataTable() a la tabla de Dependencia
     */
    init_table() {
        // Sin buscador, paginación ni contador propios de DataTables: busca y
        // pagina el servidor (ver buscar() y core/paginador.js).
        // order [] respeta el orden en que las manda el servidor.
        $('.data-table').DataTable({
            scrollCollapse: true,
            autoWidth: false,
            responsive: true,
            searching: false,
            paging: false,
            info: false,
            order: [],
            columnDefs: [
                { targets: "datatable-nosort", orderable: false,},
                { "width": "10%", "targets": 0 },
                { "width": "20%", "targets": 1 },
                { "width": "20%", "targets": 2 }
            ],
            "language": {
                'decimal': '',
                'emptyTable': 'Sin resultados',
                "info": 'Mostrando _START_ a _END_ de _TOTAL_ Entradas',
                'infoEmpty': 'Mostrando 0 to 0 of 0 Entradas',
                'infoFiltered': '(Filtrado de _MAX_ total entradas)',
                'infoPostFix': '',
                'thousands': ',',
                'lengthMenu': 'Mostrar _MENU_ Entradas',
                'loadingRecords': 'Cargando...',
                'processing': 'Procesando...',
                'search': 'Buscar:',
                'searchPlaceholder': 'Buscar....',
                'zeroRecords': 'Sin resultados encontrados',
                'paginate': {
                    'first': 'Primero',
                    'last': 'Último',
                    'next': 'Siguiente',
                    'previous': 'Anterior',
                },
                paginate: {
                    next: '<i class="ion-chevron-right"></i>',
                    previous: '<i class="ion-chevron-left"></i>'
                }
            },

        });
    }

    /**
     * buscar: consulta el padrón en el servidor (función 5, máximo 20 filas).
     * Antes se descargaba el padrón completo (función 3) y DataTables lo
     * filtraba aquí. Sin texto trae los registrados más recientemente.
     * @param texto opcional: si llega, se escribe en el buscador y se busca eso.
     */
    buscar(texto, mismaPagina) {

        if (typeof texto === 'string') { $('#buscarContribuyente').val(texto); }

        var consulta = ($('#buscarContribuyente').val() || '').trim();
        var turno = ++contribuyentes._turno;
        // Una búsqueda nueva empieza en la página 1; cambiar de página no.
        var pedido = contribuyentes.paginador.pedido(!mismaPagina);

        $('#estadoBusqueda').text('Buscando…');

        $.ajax({
            url: '../business/controller/class.contribuyentes.php',
            data: { funcion: 5, buscar: consulta, pagina: pedido.pagina, porPagina: pedido.porPagina },
            dataType: "json",
            type: "POST",
            success: function(arr) {
                // Si la persona siguió escribiendo, esta respuesta ya no vale.
                if (turno !== contribuyentes._turno) { return; }

                if (arr.ok != 1 || !arr.datos || !arr.datos.filas) {
                    contribuyentes.draw_table_documents([]);
                    contribuyentes.paginador.pintar({}, consulta);
                    $('#estadoBusqueda').text(arr.mensaje || 'No se pudo buscar. Intenta de nuevo.');
                    return;
                }

                contribuyentes.draw_table_documents(arr.datos.filas);
                contribuyentes.paginador.pintar(arr.datos, consulta);
                $('#estadoBusqueda').text(contribuyentes.textoEstado(consulta, arr.datos.total));
            },
            error: function(XMLHttpRequest, textStatus, errorThrown) {
                if (turno !== contribuyentes._turno) { return; }
                console.log('Este es el error', XMLHttpRequest, textStatus, errorThrown);
                $('#estadoBusqueda').text('No se pudo buscar. Revisa la conexión e intenta de nuevo.');
            }
        });
    }

    /** Texto bajo el buscador (el detalle de páginas lo da el paginador). */
    textoEstado(consulta, total) {
        total = parseInt(total, 10) || 0;
        if (!consulta) { return 'Registrados más recientemente primero. Escribe para buscar por documento o nombre.'; }
        if (!total) { return 'Ningún contribuyente coincide con «' + consulta + '».'; }
        return (total === 1 ? '1 resultado' : total.toLocaleString('es-CO') + ' resultados') + ' para «' + consulta + '».';
    }

    /**
     * getUsuarioById: Método para consultar la
     * información de un Dependencia
     * @param type $id: llave primaria de la tabla Dependencia
     */
    async getContribuyentesById(id) {
        
        $('#loading').show();
        $('#wrapper').addClass('body-load');
        var permiso = await _permisos.getPermisos(idRol, 312);

        if (permiso.ok != 1) {
            swal({
                type: 'warning',
                title: 'Error de privilegios',
                text: 'Usted no tiene los privilegios para realizar esta acción,' +
                    'para obtenerlos comuniquese con el admininstrador del sistema',
            });
        } else {
            $.ajax({
                url: '../business/controller/class.contribuyentes.php',
                data: { funcion: 3, ind_Id: id },
                dataType: "json",
                type: "POST",
                success: function(arr) {
                    $('#loading').hide();
                    $('#wrapper').removeClass('body-load');
                    if (arr.ok == 1) {
                        console.log('arr editar ', arr);
                        for (let datos of arr.datos) {
                            $("#ind_NumeroIdentificacion").val(datos.ind_NumeroIdentificacion);
                            $("#ind_DV").val(datos.ind_DV);
                            $("#ind_IdTipoDocumento").val(datos.ind_IdTipoDocumento);
                            $("#ind_PrimerNombre").val(datos.ind_PrimerNombre);
                            $("#ind_SegundoNombre").val(datos.ind_SegundoNombre);
                            $("#ind_PrimerApellido").val(datos.ind_PrimerApellido);
                            $("#ind_SegundoApellido").val(datos.ind_SegundoApellido);
                            $("#ind_Direccion").val(datos.ind_Direccion);
                            $("#ind_IdCiudad").val(datos.ind_IdCiudad);
                            $("#ind_Persona").val(datos.ind_Persona);
                            $("#ind_IdRegimen").val(datos.ind_IdRegimen);
                            $("#ind_Telefono").val(datos.ind_Telefono);
                            $("#ind_Email").val(datos.ind_Email);
                        }
                        contribuyentes.aplicarModoPersona($("#ind_Persona").val());
                        $("#formCrearContribuyentes").attr('action', 'javascript:contribuyentes.editContribuyentes(' + id + ')');
                        $("#btnCrearContribuyentes").empty();
                        $("#btnCrearContribuyentes").append(
                            '<span class="ti-reload"></span>' +
                            ' Actualizar'
                        );
                        $('#modal-Contribuyentes').modal({backdrop: 'static', keyboard: false})
                        $("#modal-Contribuyentes").modal('show');
                    } else {
                        swal({
                            type: 'error',
                            title: 'Error',
                            text: 'No se pudo consultar la información delos Contribuyentes',
                        });
                    }
                },
                error: function(XMLHttpRequest, textStatus, errorThrown) {
                    console.log('Este es el error', XMLHttpRequest, textStatus, errorThrown);
                }
            });
        }
    }

    /**
     * postUsuario: Método para crear Contribuyentes
     */
    postContribuyentes() {

        $('#loading').show();
        $('#wrapper').addClass('body-load');

        // Tomamos los valores del formulario
        var ind_NumeroIdentificacion = $("#ind_NumeroIdentificacion").val();
        var ind_DV = $("#ind_DV").val();
        var ind_IdTipoDocumento = $("#ind_IdTipoDocumento").val();
        var ind_PrimerNombre = $("#ind_PrimerNombre").val();
        var ind_SegundoNombre = $("#ind_SegundoNombre").val();
        var ind_PrimerApellido = $("#ind_PrimerApellido").val();
        var ind_SegundoApellido = $("#ind_SegundoApellido").val();
        var ind_Direccion = $("#ind_Direccion").val();
        var ind_IdCiudad = $("#ind_IdCiudad").val();
        var ind_Persona = $("#ind_Persona").val();
        var ind_IdRegimen = $("#ind_IdRegimen").val();
        var ind_Telefono = $("#ind_Telefono").val();
        var ind_Email = $("#ind_Email").val();

        // Luego podrías construir un objeto formData o un data: {} en tu ajax con estas variables
        var formData = {
        funcion: 1,
        ind_NumeroIdentificacion: ind_NumeroIdentificacion,
        ind_DV: ind_DV,
        ind_IdTipoDocumento: ind_IdTipoDocumento,
        ind_PrimerNombre: ind_PrimerNombre,
        ind_SegundoNombre: ind_SegundoNombre,
        ind_PrimerApellido: ind_PrimerApellido,
        ind_SegundoApellido: ind_SegundoApellido,
        ind_Direccion: ind_Direccion,
        ind_IdCiudad: ind_IdCiudad,
        ind_Persona: ind_Persona,
        ind_IdRegimen: ind_IdRegimen,
        ind_Telefono: ind_Telefono,
        ind_Email: ind_Email
        };

        $.ajax({
            url: '../business/controller/class.contribuyentes.php',
            data: formData,
            dataType: "json",
            type: "POST",
            success: function(arr) {
                $('#loading').hide();
                $('#wrapper').removeClass('body-load');
                if (arr.ok == 1) {
                    $("#formCrearContribuyentes").trigger("reset");
                    $("#modal-Contribuyentes").modal('hide');
                    // Se busca el recién creado para que quede a la vista, listo
                    // para "Gestionar".
                    contribuyentes.buscar(String(ind_NumeroIdentificacion || ''));
                    swal({
                        type: 'success',
                        title: 'Contribuyentes creada',
                        text: 'Contribuyentes creada exitosamente',
                    });
                } else {
                    // El servidor dice por qué (documento repetido, un campo
                    // obligatorio vacío, un correo mal escrito...): se muestra.
                    swal({
                        type: 'error',
                        title: 'No se pudo crear el contribuyente',
                        text: arr.mensaje || 'Revise los datos e intente de nuevo.',
                    });
                }
            },
            error: function(XMLHttpRequest, textStatus, errorThrown) {
                console.log('Este es el error', XMLHttpRequest, textStatus, errorThrown);
            }
        });
    }

    /**
     * cambiarEstado: Método para cambiar el estado de los Contribuyentes
     * @param type $id_usuario:  llave primaria de la tabla Contribuyentes
     * @param type $estado: estado actual del Contribuyentes
     */
    async cambiarEstado(id_contribuyentes, estado) {

        var permiso = await _permisos.getPermisos(idRol, 313);

        if (permiso.ok != 1) {
            swal({
                type: 'warning',
                title: 'Error de privilegios',
                text: 'Usted no tiene los privilegios para realizar esta acción,' +
                    'para obtenerlos comuniquese con el admininstrador del sistema',
            });
        } else {
            if (estado == 1) {
                var title = "¿Está seguro de inactivar el contribuyente?";
                var subtitle = "Una vez inactivado el contribuyente no podra usarse";
                var button = "Sí, inactivar";
                var est = 0;
            } else {
                var title = "¿Está seguro de activar el contribuyente?";
                var subtitle = "Una vez activado, el contribuyente podrá usarse";
                var button = "Sí, activar";
                var est = 1;
            }
            swal({
                title: title,
                text: subtitle,
                type: 'question',
                showCancelButton: true,
                confirmButtonColor: '#3085d6',
                cancelButtonColor: '#d33',
                confirmButtonText: button,
                cancelButtonText: 'Cancelar'
            }).then((result) => {
                if (result.value) {
                    $('#loading').show();
                    $('#wrapper').addClass('body-load');
                    $.ajax({
                        url: '../business/controller/class.contribuyentes.php',
                        data: { funcion: 4, ind_Id: id_contribuyentes, ind_Estado: est },
                        dataType: "json",
                        type: "POST",
                        success: function(arr) {

                            $('#loading').hide();
                            $('#wrapper').removeClass('body-load');
                            if (arr.ok == 1) {
                                contribuyentes.buscar();
                                swal({
                                    type: 'success',
                                    title: 'Contribuyente actualizado',
                                    text: 'Contribuyente actualizado exitosamente',
                                });
                            } else {
                                swal({
                                    type: 'error',
                                    title: 'Error',
                                    text: 'No se pudo actualizar el Contribuyente',
                                });
                            }
                        },
                        error: function(XMLHttpRequest, textStatus, errorThrown) {
                            console.log('Este es el error', XMLHttpRequest, textStatus, errorThrown);
                        }
                    });
                }
            })
        }
    }

    /**
     * editUsuario: Método para actualizar un Contribuyentes
     * @param type $id: llave primaria de la tabla Contribuyentes
     */
    editContribuyentes(id) {

        $('#loading').show();
        $('#wrapper').addClass('body-load');

        // Tomamos los valores del formulario
        var ind_NumeroIdentificacion = $("#ind_NumeroIdentificacion").val();
        var ind_DV = $("#ind_DV").val();
        var ind_IdTipoDocumento = $("#ind_IdTipoDocumento").val();
        var ind_PrimerNombre = $("#ind_PrimerNombre").val();
        var ind_SegundoNombre = $("#ind_SegundoNombre").val();
        var ind_PrimerApellido = $("#ind_PrimerApellido").val();
        var ind_SegundoApellido = $("#ind_SegundoApellido").val();
        var ind_Direccion = $("#ind_Direccion").val();
        var ind_IdCiudad = $("#ind_IdCiudad").val();
        var ind_Persona = $("#ind_Persona").val();
        var ind_IdRegimen = $("#ind_IdRegimen").val();
        var ind_Telefono = $("#ind_Telefono").val();
        var ind_Email = $("#ind_Email").val();

        // Luego podrías construir un objeto formData o un data: {} en tu ajax con estas variables
        var formData = {
        funcion: 2,
        ind_Id: id,
        ind_NumeroIdentificacion: ind_NumeroIdentificacion,
        ind_DV: ind_DV,
        ind_IdTipoDocumento: ind_IdTipoDocumento,
        ind_PrimerNombre: ind_PrimerNombre,
        ind_SegundoNombre: ind_SegundoNombre,
        ind_PrimerApellido: ind_PrimerApellido,
        ind_SegundoApellido: ind_SegundoApellido,
        ind_Direccion: ind_Direccion,
        ind_IdCiudad: ind_IdCiudad,
        ind_Persona: ind_Persona,
        ind_IdRegimen: ind_IdRegimen,
        ind_Telefono: ind_Telefono,
        ind_Email: ind_Email
        };

        $.ajax({
            url: '../business/controller/class.contribuyentes.php',
            data: formData,
            dataType: "json",
            type: "POST",
            success: function(arr) {
                console.log('roles', arr);
                $('#loading').hide();
                $('#wrapper').removeClass('body-load');
                if (arr.ok == 1) {
                    $("#formCrearContribuyentes").trigger("reset");
                    $("#modal-Contribuyentes").modal('hide');
                    contribuyentes.buscar();
                    // El mensaje puede traer un aviso (p. ej. que la cuenta de
                    // acceso quedó con el documento anterior): se muestra entero.
                    swal({
                        type: 'success',
                        title: 'Contribuyente actualizado',
                        text: arr.mensaje || 'Contribuyente actualizado exitosamente',
                    });
                }else {
                    swal({
                        type: 'error',
                        title: 'No se pudo actualizar el contribuyente',
                        text: arr.mensaje || 'Revise los datos e intente de nuevo.',
                    });
                }
            },
            error: function(XMLHttpRequest, textStatus, errorThrown) {
                console.log('Este es el error', XMLHttpRequest, textStatus, errorThrown);
            }
        });
    }

    /**
     * eliminar: revisa en el servidor si se puede (función 9, no borra nada) y
     * abre la ventana con lo que se va a borrar o con lo que lo impide.
     */
    eliminar(id) {
        $.ajax({
            url: '../business/controller/class.contribuyentes.php',
            data: { funcion: 9, ind_Id: id },
            dataType: 'json',
            type: 'POST',
            success: function(arr) {
                if (arr.ok != 1) {
                    swal({ type: 'error', title: 'No se pudo revisar', text: arr.mensaje || 'Intente de nuevo.' });
                    return;
                }
                contribuyentes.pintarEliminar(id, arr.datos);
                $('#modal-EliminarContribuyente').modal({ backdrop: 'static' }).modal('show');
            },
            error: function() {
                swal({ type: 'error', title: 'No se pudo revisar', text: 'Revise la conexión e intente de nuevo.' });
            }
        });
    }

    /** Todo con .text(): los nombres los escribió quien se inscribió. */
    pintarEliminar(id, d) {
        var lista = function(textos) {
            var $ul = $('<ul class="mb-0 pl-4" style="list-style:disc;">');
            textos.forEach(function(t) { $ul.append($('<li>').text(t)); });
            return $ul;
        };
        var frenado = d.impide.length > 0;

        $('#elcDocumento').text(String(d.documento).replace(/\B(?=(\d{3})+(?!\d))/g, '.'));
        $('#elcNombre').text(d.nombre || 'Sin nombre');
        $('#elcCreado').text(d.creado ? 'Inscrito el ' + d.creado.split('-').reverse().join('/') : '');

        $('#elcImpide').prop('hidden', !frenado).empty();
        $('#elcBorra, #elcCuenta').prop('hidden', frenado).empty();
        $('#elcEliminar').prop('hidden', frenado).prop('disabled', false).text('Eliminar').off('click');
        $('#elcCerrar').text(frenado ? 'Cerrar' : 'Cancelar');

        if (frenado) {
            $('#elcImpide').append('<b>No se puede eliminar.</b>').append(lista(d.impide))
                .append($('<div class="mt-2">').text('Si este registro está repetido, pida a soporte que lo una con el correcto: así no se pierde lo presentado.'));
            return;
        }

        $('#elcBorra').append($('<div class="mb-1">').text('Se va a borrar:'))
            .append(lista(['El contribuyente y su RIT'].concat(d.borra)))
            .append($('<div class="mt-2 text-muted small">').text('Desde aquí no se puede deshacer. El sistema guarda una copia y quién lo eliminó.'));

        if (!d.cuentas.length) {
            $('#elcCuenta').text('Nadie entra al sistema con este documento.');
        } else if (d.impideCuenta.length) {
            $('#elcCuenta').text('La cuenta ' + d.cuentas.join(', ') + ' no se borra. ' + d.impideCuenta.join(' '));
        } else {
            $('#elcCuenta').append(
                $('<label class="mb-0" style="cursor:pointer;">')
                    .append('<input type="checkbox" id="elcConCuenta" class="mr-2">')
                    .append(document.createTextNode('Borrar también la cuenta ' + d.cuentas.join(', '))),
                $('<div class="text-muted small">').text('Márquelo si la persona se va a inscribir de nuevo. Si no lo marca, la cuenta queda sin contribuyente hasta que le corrijan el documento en Usuarios.')
            );
        }

        $('#elcEliminar').on('click', function() { contribuyentes.confirmarEliminar(id, d); });
    }

    confirmarEliminar(id, d) {
        var $boton = $('#elcEliminar').prop('disabled', true).text('Eliminando…');
        $.ajax({
            url: '../business/controller/class.contribuyentes.php',
            data: { funcion: 10, ind_Id: id, documento: String(d.documento), suyas: String(d.suyas),
                    cuenta: $('#elcConCuenta').is(':checked') ? '1' : '0' },
            dataType: 'json',
            type: 'POST',
            success: function(arr) {
                $('#modal-EliminarContribuyente').modal('hide');
                if (arr.ok != 1) {
                    swal({ type: 'error', title: 'No se eliminó', text: arr.mensaje || 'Intente de nuevo.' });
                    return;
                }
                // Si era el que se estaba gestionando, la barra y el menú lo sueltan.
                if (localStorage.getItem('id_Contribuyente') == id) {
                    ContribActivo.fijar({ id: '', doc: '', nombre: '' });
                }
                contribuyentes.buscar(undefined, true);
                swal({ type: 'success', title: 'Contribuyente eliminado', text: arr.mensaje });
            },
            error: function() {
                $boton.prop('disabled', false).text('Eliminar');
                swal({ type: 'error', title: 'No se pudo eliminar', text: 'No hubo respuesta del servidor. Busque el contribuyente de nuevo para ver si sigue en la lista.' });
            }
        });
    }

    /**
     * getResponables: Método para consultar los Responsables
     */
    getResponsables() {

        $.ajax({
            url: '../business/controller/class.usuarios.php',
            data: { funcion: 3 },
            dataType: "json",
            type: "POST",
            success: function(arr) {
                console.log('arr', arr);
                $("#dep_IdResponsable").empty();
                $("#dep_IdResponsable").append('<option value="">Seleccion una opción</option>');
                if (arr.ok == 1) {
                    $.each(arr.datos, function(k, v) {
                        $("#dep_IdResponsable").append('<option value="' + v['usu_Id'] + '">' + v['usu_Nombre'] + '</option>');
                    });
                }
            },
            error: function(XMLHttpRequest, textStatus, errorThrown) {
                console.log('Este es el error', XMLHttpRequest, textStatus, errorThrown);
            }
        });
    
    }

    /**
     * UsuarioActivo: Método para activar el menú y facilitar
     * la navegación al usuario permitendole saber en
     * que lugar esta
     */
    UsuarioActivo() {
        $("#accordion-menu li").removeClass("active show");
        $("#accordion-menu .submenu").css("display", "none");

        // Contribuyentes es de primer nivel: la puerta de entrada del administrador.
        $("#MContribuyentes").addClass("active");
    }

    aplicarModoPersona(tipoPersona) {

        let selectDoc = $("#ind_IdTipoDocumento");

        if (tipoPersona == "2") { // Jurídica

            // Forzar NIT pero NO bloquear
            selectDoc.val("5");

            // Mostrar DV
            $("#ind_DV").closest(".col-md-2").show();
            $("#ind_DV").prop("required", true);

            // Cambiar label
            $("#ind_PrimerNombre").closest(".form-group")
                .find("label")
                .text("* Razón Social")
                .find("title").text("Razón Social");
            // Se ocultan Y se vacían: una jurídica no tiene segundo nombre ni
            // apellidos (la razón social va entera arriba). Ocultos con valor, se
            // enviaban igual y el apellido de cuando era natural quedaba guardado
            // ("SISTEMAS ERPSOFT S.A.S pp"). El servidor también los limpia.
            $("#ind_SegundoNombre").val("").closest(".col-md-6").hide();

            // Ocultar apellidos
            $("#ind_PrimerApellido").closest(".col-md-6").hide();
            $("#ind_PrimerApellido").prop("required", false).val("");
            $("#ind_SegundoApellido").val("").closest(".col-md-6").hide();

        } else { // Natural

            // Ocultar DV
            $("#ind_DV").closest(".col-md-2").hide();
            $("#ind_DV").prop("required", false).val("0");

            // Restaurar label
            $("#ind_PrimerNombre").closest(".form-group")
                .find("label")
                .text("* Primer Nombre")
                .find("title").text("Primer Nombre");
            $("#ind_SegundoNombre").closest(".col-md-6").show();
            // Mostrar apellidos
            $("#ind_PrimerApellido").closest(".col-md-6").show();
            $("#ind_PrimerApellido").prop("required", true);
            $("#ind_SegundoApellido").closest(".col-md-6").show();
        }
    }


    // Método para calcular el dígito de verificación del NIT
    calcularDigitoVerificacion(nit) {
        let vpri = new Array(16);
        let x = 0;
        let y = 0;
        let z = nit.length;

        vpri[1] = 3; vpri[2] = 7; vpri[3] = 13; vpri[4] = 17; vpri[5] = 19;
        vpri[6] = 23; vpri[7] = 29; vpri[8] = 37; vpri[9] = 41; vpri[10] = 43;
        vpri[11] = 47; vpri[12] = 53; vpri[13] = 59; vpri[14] = 67; vpri[15] = 71;

        x = 0;
        for (let i = 0; i < z; i++) {
            y = (nit.substr(i, 1));
            x += (y * vpri[z - i]);
        }

        y = x % 11;
        return (y > 1) ? 11 - y : y;
    }


    cargarCiudades() {

        $.ajax({
            url: '../business/controller/class.ciudades.php',
            type: 'POST',
            dataType: 'json',
            data: { funcion: 1 },
            success: function (arr) {

                if (arr.ok == 1) {

                    $('#ind_IdCiudad').empty();
                    $('#ind_IdCiudad').append('<option value=""></option>');

                    $.each(arr.datos, function (i, ciudad) {
                        $('#ind_IdCiudad').append(
                            `<option value="${ciudad.ciu_Id}">
                                ${ciudad.ciu_Nombre} - ${ciudad.ciu_Departamento}
                            </option>`
                        );
                    });
                }
            }
        });
    }

    /** Escapa texto para meterlo en un atributo HTML sin romper el marcado. */
    esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/"/g, '&quot;')
            .replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    /**
     * gestionar: deja al contribuyente elegido como "activo" -de donde ya leen
     * el RIT, establecimientos y las 3 declaraciones- y abre su RIT. Es la
     * puerta de entrada del administrador: a partir de aquí opera como ese
     * contribuyente, y el menú lateral muestra sus módulos bajo su nombre (antes
     * había además una ventana con los mismos cinco módulos: sobraba). El
     * ContribActivo de dist/menu.php también avisa a las otras pestañas abiertas,
     * que quedan con datos del anterior.
     */
    gestionar(id, doc, nombre) {
        // El RIT, o la primera pantalla del contribuyente que su rol puede usar
        // (interruptores del panel de Roles).
        var destino = (typeof menu !== 'undefined' && menu.pantallaDelContribuyente)
            ? menu.pantallaDelContribuyente('icaWebRit.php') : 'icaWebRit.php';
        if (!destino) {
            swal({
            type: 'warning',
            title: 'Sin secciones del contribuyente',
            text: 'Su rol puede gestionar contribuyentes, pero no tiene permiso en ninguna de sus secciones '
                + '(RIT, establecimientos o declaraciones). Pídaselo al administrador.'
        });
            return;
        }
        ContribActivo.fijar({ id: String(id), doc: String(doc || ''), nombre: nombre || '' });
        window.location = destino;
    }

}

const contribuyentes = new Contribuyentes();

// Paginado en el servidor (core/paginador.js): cambiar de página o de tamaño
// vuelve a pedir con el mismo texto buscado.
contribuyentes.paginador = Paginador.crear('#paginacionContribuyentes', {
    nombre: ['contribuyente', 'contribuyentes'],
    alCambiar: function () { contribuyentes.buscar(undefined, true); }
});

// El nombre puede traer comillas: se pasa por data-* y se lee aquí, no por onclick.
$(document).on('click', '.js-gestionar', function () {
    contribuyentes.gestionar(
        $(this).data('id'),
        $(this).data('doc'),
        $(this).data('nombre')
    );
});

// Busca mientras se escribe, con una pausa corta para no pedir por cada tecla;
// Enter busca de una. La "x" del campo (type="search") también dispara 'input'.
$(document).on('input', '#buscarContribuyente', function () {
    clearTimeout(contribuyentes._espera);
    contribuyentes._espera = setTimeout(function () { contribuyentes.buscar(); }, 300);
});
$(document).on('keydown', '#buscarContribuyente', function (e) {
    if (e.key === 'Enter') {
        e.preventDefault();
        clearTimeout(contribuyentes._espera);
        contribuyentes.buscar();
    }
});

contribuyentes.buscar();
contribuyentes.UsuarioActivo();
//contribuyentes.getResponsables();


$(document).on('change', '#ind_Persona', function () {
    contribuyentes.aplicarModoPersona($(this).val());
});

$(document).on('change', '#ind_IdTipoDocumento', function () {

    if ($(this).val() == "5") {

        $("#ind_Persona").val("2");
        contribuyentes.aplicarModoPersona("2");

    } else {

        
        $("#ind_Persona").val("1");
        contribuyentes.aplicarModoPersona("1");
    
    }
});


$(document).on('input', '#ind_NumeroIdentificacion', function () {

    if ($("#ind_IdTipoDocumento").val() == "5") {

        let nit = $(this).val();

        if (nit.length > 0) {
            let dv = contribuyentes.calcularDigitoVerificacion(nit);
            $("#ind_DV").val(dv);
        } else {
            $("#ind_DV").val("0");
        }
    }
});


$('#modal-Contribuyentes').on('shown.bs.modal', function () {

    $('#ind_IdCiudad').select2({
        dropdownParent: $('#modal-Contribuyentes'),
        placeholder: "Buscar ciudad...",
        width: '100%'
    });

});

$(document).ready(function () {
    $('#ind_IdCiudad').select2({
        placeholder: "Buscar ciudad...",
        allowClear: true,
        width: '100%'
    });

    contribuyentes.cargarCiudades();

    // Si el administrador intentó entrar a un módulo sin contribuyente activo,
    // menu.php lo trajo aquí con esta bandera. Se avisa y se limpia.
    try {
        if (sessionStorage.getItem('avisoElegirContrib')) {
            sessionStorage.removeItem('avisoElegirContrib');
            swal({
                type: 'info',
                title: 'Elige un contribuyente',
                text: 'Busca y pulsa "Gestionar" en el contribuyente con el que vas a trabajar.'
            });
        }
    } catch (e) {}
});
